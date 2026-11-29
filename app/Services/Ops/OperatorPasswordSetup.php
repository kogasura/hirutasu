<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Domain\Audit\ActorType;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use LogicException;
use SensitiveParameter;

/**
 * メールのリンクから、運営者のパスワードを決める（設計書 §11-5 の 3・4）。
 * - complete: 招待（operator_invites・72 時間）から、はじめて決める。password_set_at を立て、監査に 1 行書く。
 * - reset: 再設定（operators・60 分）から、決め直す。
 * どちらも broker の reset で token を確かめ、パスワードを書き、token を消すまでを 1 つの tx でする。
 * 止めた運営者（disabled_at）は決められない（provider が引かない・行の鍵の後にも見る）。
 * 状態の列（disabled_at）は書かない。ログインはさせない。
 */
final class OperatorPasswordSetup
{
    /** 招待の broker（config/auth.php） */
    private const string INVITE_BROKER = 'operator_invites';

    /** 再設定の broker（config/auth.php） */
    private const string RESET_BROKER = 'operators';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 招待のリンクから、はじめてパスワードを決める。決めたら true。
     * token が違う・期限が切れた・止めてある・もう決めてあるときは false（何も書かない）。
     */
    public function complete(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        return $this->apply(self::INVITE_BROKER, $email, $token, $password, function (Operator $operator): bool {
            // 同じ token が同時に 2 回使われても、後の側はここで断る
            if ($operator->password_set_at !== null) {
                return false;
            }

            $operator->forceFill(['password_set_at' => CarbonImmutable::now('UTC')]);

            return true;
        }, 'operator.password_set');
    }

    /**
     * 再設定のリンクから、パスワードを決め直す。決めたら true。
     * token が違う・期限が切れた・止めてある・まだ招待を受けていないときは false（何も書かない）。
     */
    public function reset(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        // 招待しただけの人は、招待のリンクで決める
        return $this->apply(self::RESET_BROKER, $email, $token, $password, fn (Operator $operator): bool => $operator->password_set_at !== null, null);
    }

    /**
     * broker の reset を tx の中で呼ぶ。パスワードを書く前に行の鍵を取り、止めていないかと accept を見直す。
     *
     * @param  callable(Operator): bool  $accept  鍵を取った行を見て、書いてよければ true（行に足す値もここで入れる）
     * @param  string|null  $auditAction  監査に書く action。null なら書かない
     */
    private function apply(
        string $brokerName,
        string $email,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
        callable $accept,
        ?string $auditAction,
    ): bool {
        $broker = self::broker($brokerName);
        // ハッシュは tx の外で作る（行の鍵を持つ間を短くする）。cast はハッシュの値をそのまま持つ
        $hash = Hash::make($password);
        $done = false;

        DB::transaction(function () use ($broker, $email, $token, $password, $hash, $accept, $auditAction, &$done): void {
            $broker->reset(
                ['email' => $email, 'token' => $token, 'password' => $password],
                function (CanResetPassword $user) use ($hash, $accept, $auditAction, &$done): void {
                    if (! $user instanceof Operator) {
                        throw new LogicException('運営者の broker の利用者の形が違います。');
                    }

                    $target = Operator::query()->lockForUpdate()->find($user->id);

                    // 確かめた後に止められたときも断る（token は broker が消す）
                    if ($target === null || $target->disabled_at !== null || ! $accept($target)) {
                        return;
                    }

                    $target->forceFill(['password' => $hash]);
                    $target->save();

                    if ($auditAction !== null) {
                        // token・メール・パスワードは metadata に書かない
                        $this->audit->write(ActorType::Operator, $target->id, $auditAction, 'operator', $target->id);
                    }

                    $done = true;
                },
            );
        });

        return $done;
    }

    private static function broker(string $name): PasswordBroker
    {
        $broker = Password::broker($name);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('パスワードの broker の形が違います。');
        }

        return $broker;
    }
}
