<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Site\GateReason;
use App\Domain\Site\OrderAvailability;
use App\Domain\Site\QrIssueGate;
use App\Domain\Site\QrIssueGateInput;
use App\Models\Kitchen;
use App\Models\Operator;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Audit\AuditLogger;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 運営者が現場に店を割り当てて QR を出す・止める（設計書 §6-1 O-2・O-3・O-4・O-1b・D-38・D-39・§10-3）。
 *
 * QR は現場 × 店で 1 枚（site_qrs の一意）。トークンは DB に置かず、PII_INDEX_KEY のハッシュだけを持つ。
 * トークン（URL）は出したときの戻り値でだけ返す。監査の metadata にトークンもハッシュも書かない。
 * 止めた QR（token_hash が NULL）の組にもう一度出すと、同じ行に新しいハッシュを書く（古い URL は使えないまま）。
 */
final class SiteQrIssuer
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Tokens $tokens,
        private readonly QrIssueGate $gate,
    ) {}

    /**
     * 現場に店を割り当てて QR を出す。1 つの tx で、行と監査を 1 行ずつ書く。
     * 断るとき（止めた現場・掲載中でない店・もう出してある・関門を通らない）は何も書かない。
     * render は URL から札に載せる物（QR の SVG）を作る。書く前に呼び、落ちたら何も書かずにそのまま落とす。
     *
     * @param  Closure(string): string  $render
     * @return array{kitchen: Kitchen, url: string, svg: string}
     *
     * @throws DomainException 出せないとき（文は画面にそのまま出す）
     */
    public function issue(Site $site, int $kitchenId, Operator $by, Closure $render): array
    {
        $token = Tokens::generateQr();
        // URL と QR の SVG は書く前に作る。app.url の誤り・QR を作る拡張が無いなどで作れないときは、
        // 何も書かずに落とす（知られないトークンの QR を残さない・同じ組の出し直しを塞がない）
        $url = self::urlFor($token);
        $svg = $render($url);

        $kitchen = DB::transaction(function () use ($site, $kitchenId, $by, $token): Kitchen {
            // 現場の行を先に握る。同じ現場への出すが重なっても、1 つずつ進む（一意に当たって落ちない）
            $target = Site::query()->lockForUpdate()->findOrFail($site->id);

            if ($target->stopped_at !== null) {
                throw new DomainException('止めた現場には QR を出せません');
            }

            // 出している間に店が止められたり、公開を下ろされたりしないように握る。共有のロックにしないのは、
            // 同じ店を別の現場に同時に割り当てても、記号（ReceiptCodes）を 1 つずつ決めるため
            $kitchen = self::published(Kitchen::query())->whereKey($kitchenId)->lockForUpdate()->first();

            if ($kitchen === null) {
                throw new DomainException('掲載中の店を選んでください');
            }

            $qr = SiteQr::query()
                ->where('site_id', $target->id)
                ->where('kitchen_id', $kitchen->id)
                ->lockForUpdate()
                ->first();

            if ($qr !== null && $qr->token_hash !== null) {
                throw new DomainException('この店の QR はもう出してあります');
            }

            $this->assertGate($kitchen);

            $reissued = $qr !== null;
            $qr ??= new SiteQr;
            $qr->forceFill([
                'site_id' => $target->id,
                'kitchen_id' => $kitchen->id,
                // 一度配った記号は、出し直しても変えない
                'receipt_code' => $qr->receipt_code ?? ReceiptCodes::nextFor($target->id, $kitchen->id),
                'token_hash' => $this->tokens->hash($token),
                'issued_at' => CarbonImmutable::now('UTC'),
            ]);
            $qr->save();

            $this->audit->write(ActorType::Operator, $by->id, 'site_qr.issued', 'site_qr', $qr->id, [
                'detail' => ['siteId' => $target->id, 'kitchenId' => $kitchen->id, 'reissued' => $reissued],
            ]);

            return $kitchen;
        });

        return ['kitchen' => $kitchen, 'url' => $url, 'svg' => $svg];
    }

    /**
     * QR を止める（token_hash を NULL にする）。止めた現場でも止められる（いつも安全側）。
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

            $target->forceFill(['token_hash' => null]);
            $target->save();

            $this->audit->write(ActorType::Operator, $by->id, 'site_qr.stopped', 'site_qr', $target->id, [
                'detail' => ['siteId' => $target->site_id, 'kitchenId' => $target->kitchen_id],
            ]);

            return true;
        });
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
     * 現場ごとの担当店舗の名前（admin-design S-3・現場の一覧の列）。QR が有効な店を、割り当てた順（site_qrs の id の順・
     * 現場の詳細の表と同じ順）に並べる。消した店も入れる（QR の行は有効なまま残り、詳細の表にも出るので、数を合わせる）。
     * 現場の数によらず、引くのは QR と店の 2 本だけ。
     *
     * @return array<int, list<string>> 現場の id → 店名（担当店舗が無い現場は入らない）
     */
    public function activeKitchenNamesBySite(): array
    {
        $qrs = SiteQr::query()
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
     * 担当店舗の表の「注文」の列の字（admin-design S-12・§6）。判定は OrderAvailability。
     * 店が掲載中か（APPROVED・公開・消していない）は、published() と KitchenDirectory::isPublished と同じ条件で見る。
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
     * 割り当てられる店（O-3）。掲載中の店のうち、この現場に有効な QR がまだ無い店。都道府県では絞らない。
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
     * 掲載中（APPROVED・公開・削除なし）の店に絞る。削除なしは SoftDeletes の既定の scope が見る。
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
     * QR の関門（D-39）。販売を始めた後（hirutasu.launched が true）だけ、取り決め・許可・保険の 5 列を見る。
     *
     * @throws DomainException 通らないとき（足りない物を文に並べる）
     */
    private function assertGate(Kitchen $kitchen): void
    {
        $result = $this->gate->check(new QrIssueGateInput(
            launched: config('hirutasu.launched') === true,
            agreementVersion: $kitchen->agreement_version,
            agreementSignedAt: $kitchen->agreement_signed_at,
            permitNo: $kitchen->permit_no,
            permitExpiresOn: $kitchen->permit_expires_on,
            insuranceConfirmedAt: $kitchen->insurance_confirmed_at,
            today: CarbonImmutable::now('UTC'),
        ));

        if ($result->allowed) {
            return;
        }

        $labels = array_map(self::gateLabel(...), $result->reasons);

        throw new DomainException('取り決め・許可・保険がそろっていないので出せません（'.implode('・', $labels).'）');
    }

    private static function gateLabel(GateReason $reason): string
    {
        return match ($reason) {
            GateReason::AgreementVersion => '取り決めの版',
            GateReason::AgreementSignedAt => '取り決めを結んだ日',
            GateReason::PermitNo => '営業許可の番号',
            GateReason::PermitExpiresOn => '営業許可の期限',
            GateReason::PermitExpired => '営業許可の期限が切れています',
            GateReason::InsuranceConfirmedAt => '保険を確かめた日',
        };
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
