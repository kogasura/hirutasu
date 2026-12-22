<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\TrustedDevices;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use LogicException;
use SensitiveParameter;

/**
 * メールのリンクから、運営者のパスワードを決める（設計書 §11-5 の 3・4）。
 * - complete: 招待（operator_invites・72 時間）から、はじめて決める。password_set_at を立て、監査に 1 行書く。
 * - reset: 再設定（operators・60 分）から、決め直す。監査に 1 行書く。
 * どちらも broker の reset で token を確かめ、パスワードを書き、token を消すまでを 1 つの tx でする。
 * 止めた運営者（disabled_at）は決められない（provider が引かない・行の鍵の後にも見る）。
 * 状態の列（disabled_at）は書かない。ログインはさせない。
 * 決め直すときは、同じ tx で信じた端末を全部消す（D-105）。リンクを開いた端末を信じるのは呼ぶ側（tx の外・別の tx）。
 */
final class OperatorPasswordSetup
{
    /** 招待の broker（config/auth.php） */
    private const string INVITE_BROKER = 'operator_invites';

    /** 再設定の broker（config/auth.php） */
    public const string RESET_BROKER = 'operators';

    /**
     * リンクを断るまでの最短の時間（マイクロ秒）。待ち時間でメールの有無を出さない。
     * token のハッシュ（bcrypt）の比べだけで約 0.2 秒掛かるので、それより長く取る。
     */
    private const int TIMEBOX_MICROSECONDS = 500000;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TrustedDevices $devices,
    ) {}

    /**
     * 再設定の相手を引く条件。パスワードを決めた人だけ（止めた人は provider が引かない）。
     *
     * @return array<int|string, mixed>
     */
    public static function resetCredentials(string $email): array
    {
        return [
            'email' => $email,
            /** @param Builder<Operator> $query */
            static fn (Builder $query): Builder => $query->whereNotNull('password_set_at'),
        ];
    }

    /** 招待のリンク（token と email）が今使えるか。もうパスワードを決めた人には使えない。token は使わない */
    public function inviteLinkValid(string $email, #[SensitiveParameter] string $token): bool
    {
        return self::linkValid(self::INVITE_BROKER, [
            'email' => $email,
            /** @param Builder<Operator> $query */
            static fn (Builder $query): Builder => $query->whereNull('password_set_at'),
        ], $token);
    }

    /** 再設定のリンク（token と email）が今使えるか。token は使わない */
    public function resetLinkValid(string $email, #[SensitiveParameter] string $token): bool
    {
        return self::linkValid(self::RESET_BROKER, self::resetCredentials($email), $token);
    }

    /**
     * 招待のリンクから、はじめてパスワードを決める。決めたら、その運営者（書いた後の行）。
     * token が違う・期限が切れた・止めてある・もう決めてあるときは null（何も書かない）。
     */
    public function complete(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): ?Operator
    {
        return $this->apply(self::INVITE_BROKER, $email, $token, $password, function (Operator $operator): bool {
            // token が残っていても、もう決めた人は断る
            if ($operator->password_set_at !== null) {
                return false;
            }

            $operator->forceFill(['password_set_at' => CarbonImmutable::now('UTC')]);

            return true;
        }, 'operator.password_set');
    }

    /**
     * 再設定のリンクから、パスワードを決め直す。決めたら、その運営者（書いた後の行）。信じた端末は全部消す。
     * token が違う・期限が切れた・止めてある・まだ招待を受けていないときは null（何も書かない）。
     */
    public function reset(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): ?Operator
    {
        return $this->apply(self::RESET_BROKER, $email, $token, $password, function (Operator $operator): bool {
            // 招待しただけの人は、招待のリンクで決める
            if ($operator->password_set_at === null) {
                return false;
            }

            // パスワードを書く同じ tx で消す（決め直した端末だけを、後で呼ぶ側が信じ直す）
            $this->devices->forgetAll($operator);
            // ログインの版を上げ、前からのセッションを切る（App\Auth\OperatorLoginVersion）
            $operator->forceFill(['login_version' => $operator->login_version + 1]);

            return true;
        }, 'operator.password_reset');
    }

    /**
     * broker の reset を tx の中で呼ぶ。パスワードを書く前に行の鍵を取り、token・止めていないか・accept を見直す。
     *
     * @param  callable(Operator): bool  $accept  鍵を取った行を見て、書いてよければ true（行に足す値もここで入れる）
     * @param  string  $auditAction  監査に書く action
     * @return Operator|null 書いたら、その運営者（書いた後の行）
     */
    private function apply(
        string $brokerName,
        string $email,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
        callable $accept,
        string $auditAction,
    ): ?Operator {
        // tx の外で待つ（待つ間に行の鍵を持たない）
        return (new Timebox)->call(function (Timebox $timebox) use ($brokerName, $email, $token, $password, $accept, $auditAction): ?Operator {
            $broker = self::broker($brokerName);

            // 無いメールなら、ハッシュを作らずに断る
            if ($broker->getUser(['email' => $email]) === null) {
                return null;
            }

            /** @var Operator|null $done */
            $done = null;

            DB::transaction(function () use ($broker, $email, $token, $password, $accept, $auditAction, &$done): void {
                $broker->reset(
                    ['email' => $email, 'token' => $token, 'password' => $password],
                    function (CanResetPassword $user) use ($broker, $token, $password, $accept, $auditAction, &$done): void {
                        if (! $user instanceof Operator) {
                            throw new LogicException('運営者の broker の利用者の形が違います。');
                        }

                        $target = Operator::query()->lockForUpdate()->find($user->id);

                        // 同じ token が同時に 2 回使われたら、後の側は鍵を待つ間に先の側が token を消している。
                        // 確かめた後に止められたときも断る（token は broker が消す）
                        if ($target === null
                            || ! $broker->tokenExists($target, $token)
                            || $target->disabled_at !== null
                            || ! $accept($target)) {
                            return;
                        }

                        // ハッシュは token を確かめた後に作る。cast はハッシュの値をそのまま持つ
                        $target->forceFill(['password' => Hash::make($password)]);
                        $target->save();

                        // token・メール・パスワードは metadata に書かない
                        $this->audit->write(ActorType::Operator, $target->id, $auditAction, 'operator', $target->id);

                        $done = $target;
                    },
                );
            });

            // 決められたときは待たない
            if ($done !== null) {
                $timebox->returnEarly();
            }

            return $done;
        }, self::TIMEBOX_MICROSECONDS);
    }

    /**
     * @param  array<int|string, mixed>  $credentials
     */
    private static function linkValid(string $brokerName, array $credentials, #[SensitiveParameter] string $token): bool
    {
        $broker = self::broker($brokerName);

        return (new Timebox)->call(static function () use ($broker, $credentials, $token): bool {
            $operator = $broker->getUser($credentials);

            return $operator !== null && $broker->tokenExists($operator, $token);
        }, self::TIMEBOX_MICROSECONDS);
    }

    /** getUser と tokenExists は契約（Contracts の PasswordBroker）に無いので、具象の型にそろえる */
    private static function broker(string $name): PasswordBroker
    {
        $broker = Password::broker($name);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('パスワードの broker の形が違います。');
        }

        return $broker;
    }
}
