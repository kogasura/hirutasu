<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Auth\LoginGuard;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\TrustedDevice;
use App\Services\Audit\AuditLogger;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 信じた端末（設計書 §10-5・D-105）。新しい端末でコードが合ったとき・メールのリンクで本人と分かったときに足す。
 * 端末の cookie のトークンは DB に置かない（Tokens::hash の HMAC だけ）。cookie は呼ぶ側が App\Auth\DeviceCookie で積む。
 * 期限は最後に使ってから device_days 日。1 アカウント max_devices 台まで（超えたら、最後に使ったのが古い物から消す）。
 * 足す・消すときは、先にアカウントの行を握る（同時に 2 台を足しても上限を超えない。止める処理と同じ順に握る）。
 * 時刻は PHP で決めた UTC を渡す（SQL の NOW() を使わない）。
 */
final class TrustedDevices
{
    /** 端末を信じた道（監査の metadata の via） */
    public const string VIA_CODE = 'code';

    public const string VIA_SIGNUP = 'signup';

    public const string VIA_RESET = 'reset';

    public const string VIA_INVITE = 'invite';

    /** last_used_at を書き直す間（1 日に 1 回まで・書き込みを増やさない） */
    private const int TOUCH_SECONDS = 86400;

    public function __construct(
        private readonly Tokens $tokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * この端末を信じる。1 つの tx で、アカウントの行を握って見直し、古い行を消し、行を足し、監査を 1 行書く。
     * 握った後に、止めた・消した・ログインの版が渡した物と違う・（運営者は）パスワードをまだ決めていない、
     * のどれかなら何もせず null を返す。
     *
     * @param  string  $via  self::VIA_* のどれか
     * @return string|null 端末の cookie に入れるトークン（生）。信じなければ null
     */
    public function trust(KitchenAccount|Operator $account, string $via): ?string
    {
        $guard = LoginGuard::of($account);
        $token = Tokens::generate();
        $hash = $this->tokens->hash($token);
        $now = CarbonImmutable::now('UTC');

        $trusted = DB::transaction(function () use ($account, $guard, $via, $hash, $now): bool {
            if (! self::lockStillActive($account)) {
                return false;
            }

            $column = $guard->deviceColumn();

            // 期限の切れた行と、上限を超える古い行を消してから足す
            TrustedDevice::query()
                ->where($column, $account->id)
                ->where('last_used_at', '<=', self::expiredBefore($now))
                ->delete();

            // 足す 1 台の分をあける（新しい順に並べ、上限 - 1 台より後ろを消す）
            $ids = TrustedDevice::query()
                ->where($column, $account->id)
                ->orderByDesc('last_used_at')
                ->orderByDesc('id')
                ->pluck('id')
                ->all();
            $old = array_slice($ids, max(config()->integer('hirutasu.login_code.max_devices') - 1, 0));

            if ($old !== []) {
                TrustedDevice::query()->whereKey($old)->delete();
            }

            $device = new TrustedDevice;
            $device->forceFill([
                $column => $account->id,
                'token_hash' => $hash,
                'last_used_at' => $now,
                'created_at' => $now,
            ]);
            $device->save();

            // トークン・メール・IP は metadata に書かない
            $this->audit->write(
                $guard->actorType(),
                $account->id,
                $guard->auditTarget().'.device_trusted',
                $guard->auditTarget(),
                $account->id,
                ['detail' => ['via' => $via]],
            );

            return true;
        });

        return $trusted ? $token : null;
    }

    /**
     * そのアカウントの信じた端末を全部消す（止める・パスワードを決め直す）。
     * tx の中で、アカウントの行を握った後に呼ぶ。
     *
     * @throws LogicException tx の外で呼んだとき
     */
    public function forgetAll(KitchenAccount|Operator $account): void
    {
        if (DB::transactionLevel() <= 0) {
            throw new LogicException('信じた端末は、アカウントの行を握った tx の中で消してください。');
        }

        TrustedDevice::query()->where(LoginGuard::of($account)->deviceColumn(), $account->id)->delete();
    }

    /**
     * 端末の cookie のトークンが、このアカウントの生きている信じた端末なら、その行。違えば null。
     * 持ち主は guard ごとの列で見る（別のアカウント・別の guard の端末では当たらない）。
     */
    public function find(KitchenAccount|Operator $account, #[\SensitiveParameter] string $token): ?TrustedDevice
    {
        return TrustedDevice::query()
            ->where('token_hash', $this->tokens->hash($token))
            ->where(LoginGuard::of($account)->deviceColumn(), $account->id)
            ->where('last_used_at', '>', self::expiredBefore(CarbonImmutable::now('UTC')))
            ->first();
    }

    /**
     * 使った端末の期限を延ばす（last_used_at を今にする）。書くのは前に書いてから 1 日たったときだけ。
     *
     * @return bool 書いたら true（呼ぶ側は端末の cookie を出し直して、cookie の期限も延ばす）
     */
    public function touch(TrustedDevice $device): bool
    {
        $now = CarbonImmutable::now('UTC');

        $updated = TrustedDevice::query()
            ->whereKey($device->id)
            ->where('last_used_at', '<=', self::format($now->subSeconds(self::TOUCH_SECONDS)))
            ->update(['last_used_at' => self::format($now)]);

        return $updated > 0;
    }

    /**
     * アカウントの行を握って引き直し、まだ信じてよいかを見る。tx の中で呼ぶ。
     */
    private static function lockStillActive(KitchenAccount|Operator $account): bool
    {
        if ($account instanceof KitchenAccount) {
            // 消した行（soft delete）は引かない
            $locked = KitchenAccount::query()->lockForUpdate()->find($account->id);

            return $locked !== null
                && $locked->disabled_at === null
                && $locked->login_version === $account->login_version;
        }

        $locked = Operator::query()->lockForUpdate()->find($account->id);

        return $locked !== null
            && $locked->disabled_at === null
            && $locked->password_set_at !== null
            && $locked->login_version === $account->login_version;
    }

    /** この時刻より前に最後に使った行は、期限が切れている */
    private static function expiredBefore(CarbonImmutable $now): string
    {
        return self::format($now->subDays(config()->integer('hirutasu.login_code.device_days')));
    }

    /** where と一括の書き換えに渡す UTC の時刻（DATETIME(6) の形） */
    private static function format(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.u');
    }
}
