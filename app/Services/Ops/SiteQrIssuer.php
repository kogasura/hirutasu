<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Site\OrderAvailability;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Audit\AuditLogger;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が現場と店を紐づけて QR を出す・出し直す・止める（設計書 §6-1 O-2・O-3・O-4・O-1b・D-38・D-86・§10-3・admin-design §5-4）。
 * 取り決め・許可・保険を見る関門（D-39）は D-84 でなくした。
 *
 * QR は現場 × 店で 1 枚（site_qrs の一意）。トークンは、引くための PII_INDEX_KEY のハッシュ（token_hash）と、
 * 札を後から開くための APP_KEY の暗号文（token_encrypted・SiteQr の encrypted の cast）で持つ（D-86・QR-6）。平文は置かない。
 * 監査の metadata にトークンもハッシュも書かない。止めると両方を消す（QR-8）。
 * 止めた QR（token_hash が NULL）の組にもう一度出すと、同じ行に新しいトークンを書く（古い URL は使えないまま）。
 * 現場からも店からも、出すのは issue の 1 つの道（決まりを 2 つ書かない）。
 */
final class SiteQrIssuer
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Tokens $tokens,
    ) {}

    /**
     * 現場と店を紐づけて QR を出す。1 つの tx で、行と監査を 1 行ずつ書く。
     * 断るとき（無い現場・止めた現場・公開でない店・もう紐づけてある）は何も書かない。
     *
     * @throws DomainException 出せないとき（文は画面にそのまま出す）
     */
    public function issue(int $siteId, int $kitchenId, Operator $by): SiteQr
    {
        $token = Tokens::generateQr();

        return DB::transaction(function () use ($siteId, $kitchenId, $by, $token): SiteQr {
            [$site, $kitchen] = self::lockIssuable($siteId, $kitchenId);

            $qr = SiteQr::query()
                ->where('site_id', $site->id)
                ->where('kitchen_id', $kitchen->id)
                ->lockForUpdate()
                ->first();

            if ($qr !== null && $qr->token_hash !== null) {
                throw new DomainException('もう紐づけてあります');
            }

            $reissued = $qr !== null;
            $qr ??= new SiteQr;
            $this->writeToken($qr, $site, $kitchen, $token, $by, $reissued);

            return $qr;
        });
    }

    /**
     * 有効な QR を出し直す（S-14）。1 つの tx で、今の QR を止めて、同じ行（同じ現場 × 店）に新しいトークンを書く。
     * 前の URL（貼ってある札）は使えなくなる。記号は変えない。監査は「止める」→「出す」の 2 回の操作と同じ 2 行。
     * 断るとき（止めた現場・公開でない店・もう止めてある QR）は何も変えない（前の QR は使えるまま）。
     * 握る順は issue と同じ（現場 → 店 → QR）。同じ QR を 2 人が同時に出し直しても、1 つずつ進み、有効な QR は 1 つのまま。
     *
     * @throws DomainException 出し直せないとき（文は画面にそのまま出す）
     */
    public function reissue(SiteQr $qr, Operator $by): SiteQr
    {
        $token = Tokens::generateQr();

        return DB::transaction(function () use ($qr, $by, $token): SiteQr {
            [$site, $kitchen] = self::lockIssuable($qr->site_id, $qr->kitchen_id);

            $target = SiteQr::query()->lockForUpdate()->findOrFail($qr->id);

            if ($target->token_hash === null) {
                throw new DomainException('止めた QR は出し直せません');
            }

            $this->audit->write(ActorType::Operator, $by->id, 'site_qr.stopped', 'site_qr', $target->id, [
                'detail' => ['siteId' => $target->site_id, 'kitchenId' => $target->kitchen_id],
            ]);
            $this->writeToken($target, $site, $kitchen, $token, $by, true);

            return $target;
        });
    }

    /**
     * QR を止める（token_hash と token_encrypted を NULL にする・QR-8）。止めた現場でも止められる（いつも安全側）。
     * もう止めてあれば何もしない（押し直しで監査を重ねない）。
     *
     * @return bool 止めたら true・もう止めてあれば false
     */
    public function stop(SiteQr $qr, Operator $by): bool
    {
        return DB::transaction(function () use ($qr, $by): bool {
            $target = SiteQr::query()->lockForUpdate()->findOrFail($qr->id);

            if ($target->token_hash === null) {
                return false;
            }

            $target->forceFill(['token_hash' => null, 'token_encrypted' => null]);
            $target->save();

            $this->audit->write(ActorType::Operator, $by->id, 'site_qr.stopped', 'site_qr', $target->id, [
                'detail' => ['siteId' => $target->site_id, 'kitchenId' => $target->kitchen_id],
            ]);

            return true;
        });
    }

    /**
     * 札に載せる URL（QR-6〜QR-8）。止めた QR と、暗号化したトークンを持たない QR（この列を足す前に出した物）は null・解けない暗号文・今のハッシュと合わない暗号文は null。
     */
    public function cardUrl(SiteQr $qr): ?string
    {
        $encrypted = $qr->getRawOriginal('token_encrypted');

        if (! $qr->hasCard() || ! is_string($encrypted)) {
            return null;
        }

        // 解けない暗号文（APP_KEY を替えた・壊れた）と、今のハッシュと合わない暗号文（前の版のコードで出し直した行に残った物）は、
        // 札を出さない（使えない札を刷らせない）。出し直せば開ける
        try {
            $token = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }

        if (! hash_equals((string) $qr->token_hash, $this->tokens->hash($token))) {
            return null;
        }

        return self::urlFor($token);
    }

    /**
     * 現場の QR の一覧（出した順）。店は消した店も引く（QR の行は残るので）。
     *
     * @return Collection<int, SiteQr>
     */
    public function qrsOf(Site $site): Collection
    {
        return SiteQr::query()
            ->where('site_id', $site->id)
            ->with(['kitchen' => fn ($query) => $query->withTrashed()])
            ->orderBy('id')
            ->get();
    }

    /**
     * 現場ごとの担当店舗の名前（admin-design S-3・現場の一覧の列）。QR が有効な店を、紐づけた順（site_qrs の id の順・
     * 現場の詳細の担当店舗と同じ順）に並べる。消した店も入れる（QR の行は有効なまま残り、詳細の担当店舗にも出るので、数を合わせる）。
     * 引くのは渡した現場（一覧の出すページの行）の分だけ。現場の数によらず、引くのは QR と店の 2 本だけ。
     *
     * @param  iterable<Site>  $sites
     * @return array<int, list<string>> 現場の id → 店名（担当店舗が無い現場は入らない）
     */
    public function activeKitchenNamesBySite(iterable $sites): array
    {
        $ids = [];
        foreach ($sites as $site) {
            $ids[] = $site->id;
        }

        if ($ids === []) {
            return [];
        }

        $qrs = SiteQr::query()
            ->whereIn('site_id', $ids)
            ->whereNotNull('token_hash')
            ->with(['kitchen' => fn ($query) => $query->withTrashed()])
            ->orderBy('id')
            ->get();

        $names = [];
        foreach ($qrs as $qr) {
            // 店の行は外部キーで残る（消すのは soft delete）。引けなければ数えない
            if ($qr->kitchen !== null) {
                $names[$qr->site_id][] = KitchenDirectory::displayName($qr->kitchen);
            }
        }

        return $names;
    }

    /**
     * 現場の一覧の「担当店舗」の絞り込みの選択肢。どこかの現場に有効な QR がある店（消した店も・一覧の列と同じ）を、
     * 名前の順（同じ名前は id の順）に並べる。
     *
     * @return array<int, string> 店の id → 店名
     */
    public function assignedKitchenOptions(): array
    {
        $kitchens = Kitchen::withTrashed()
            ->whereIn('id', SiteQr::query()->whereNotNull('token_hash')->select('kitchen_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $options = [];
        foreach ($kitchens as $kitchen) {
            $options[$kitchen->id] = KitchenDirectory::displayName($kitchen);
        }

        return $options;
    }

    /**
     * 担当店舗の「注文」の項目の字（admin-design S-12・§6）。判定は OrderAvailability。
     * 店が公開か（APPROVED・公開・消していない）は、published() と KitchenDirectory::isPublished と同じ条件で見る。
     * 店は消した店も引いて渡す（消した店は「店が停止」になる）。
     */
    public static function orderLabel(SiteQr $qr, Site $site, Kitchen $kitchen): string
    {
        return OrderAvailability::label(
            qrActive: $qr->token_hash !== null,
            siteActive: $site->stopped_at === null,
            kitchenListed: ! $kitchen->trashed() && KitchenDirectory::isPublished($kitchen),
        );
    }

    /**
     * 現場に紐づけられる店（QR-2）。公開の店のうち、この現場に有効な QR がまだ無い店。都道府県では絞らない。
     *
     * @return Collection<int, Kitchen>
     */
    public function assignableKitchens(Site $site): Collection
    {
        return self::published(Kitchen::query())
            ->whereNotIn('id', SiteQr::query()->where('site_id', $site->id)->whereNotNull('token_hash')->select('kitchen_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * 店を紐づけられる現場（QR-3）。稼働している現場のうち、この店の有効な QR がまだ無い現場。
     *
     * @return Collection<int, Site>
     */
    public function assignableSites(Kitchen $kitchen): Collection
    {
        return Site::query()
            ->whereNull('stopped_at')
            ->whereNotIn('id', SiteQr::query()->where('kitchen_id', $kitchen->id)->whereNotNull('token_hash')->select('site_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * 出す前に、現場の行と店の行を握って確かめる（issue と reissue の共通）。
     * 現場の行を先に握る。同じ現場への出すが重なっても、1 つずつ進む（一意に当たって落ちない）。
     * 出している間に店が止められたり、公開を下ろされたりしないように店も握る。共有のロックにしないのは、
     * 同じ店を別の現場に同時に紐づけても、記号（ReceiptCodes）を 1 つずつ決めるため。
     *
     * @return array{Site, Kitchen}
     *
     * @throws DomainException 出せないとき
     */
    private static function lockIssuable(int $siteId, int $kitchenId): array
    {
        $site = Site::query()->lockForUpdate()->find($siteId);

        if ($site === null) {
            throw new DomainException('現場を選んでください');
        }

        if ($site->stopped_at !== null) {
            throw new DomainException('止めた現場には QR を出せません');
        }

        $kitchen = self::published(Kitchen::query())->whereKey($kitchenId)->lockForUpdate()->first();

        if ($kitchen === null) {
            throw new DomainException('公開でない店には QR を出せません');
        }

        return [$site, $kitchen];
    }

    /**
     * 新しいトークンを、ハッシュと暗号文で書き、監査（site_qr.issued）を 1 行書く。現場と店の行を握った後で呼ぶ。
     * 一度配った記号は、出し直しても変えない。
     */
    private function writeToken(SiteQr $qr, Site $site, Kitchen $kitchen, #[\SensitiveParameter] string $token, Operator $by, bool $reissued): void
    {
        // 前の暗号文は、元の値から外してから書く。残すと、save が変わったかを比べるときに前の暗号文を解こうとし、
        // 解けない暗号文（APP_KEY を替えた・壊れた）の行を出し直せなくなる
        $qr->setRawAttributes(Arr::except($qr->getAttributes(), ['token_encrypted']), true);

        $qr->forceFill([
            'site_id' => $site->id,
            'kitchen_id' => $kitchen->id,
            'receipt_code' => $qr->receipt_code ?? ReceiptCodes::nextFor($site->id, $kitchen->id),
            'token_hash' => $this->tokens->hash($token),
            'token_encrypted' => $token,
            'issued_at' => CarbonImmutable::now('UTC'),
        ]);
        $qr->save();

        $this->audit->write(ActorType::Operator, $by->id, 'site_qr.issued', 'site_qr', $qr->id, [
            'detail' => ['siteId' => $site->id, 'kitchenId' => $kitchen->id, 'reissued' => $reissued],
        ]);
    }

    /**
     * 公開（APPROVED・公開・削除なし）の店に絞る。削除なしは SoftDeletes の既定の scope が見る。
     * KitchenDirectory::isPublished と同じ条件（変えるときは両方を一緒に直す）。
     *
     * @param  Builder<Kitchen>  $query
     * @return Builder<Kitchen>
     */
    private static function published(Builder $query): Builder
    {
        return $query->where('status', KitchenStatus::Approved)->whereNotNull('published_at');
    }

    /**
     * 札と画面に出す URL（設計書 §9-10: APP_URL から組む。ドメインをコードと DB に書かない）。
     * パスは注文者のメニューの route（public.guest.menu）から組む（字で二重に持たない）。
     */
    private static function urlFor(#[\SensitiveParameter] string $token): string
    {
        return rtrim(config()->string('app.url'), '/').route('public.guest.menu', ['token' => $token], absolute: false);
    }
}
