<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Models\KitchenAccount;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\TrustedDevices;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * 店のオーナーが、メールのリンクからパスワードを決め直す（設計書 §11-4 の 7・D-105）。broker は kitchen_accounts。
 * broker の reset で token を確かめ、パスワードを書き、token を消すまでを 1 つの tx でする（OperatorPasswordSetup と同じ形）。
 * パスワードを書く前に行の鍵を取り、token と止めていないかを見直す。
 * 書くときは「ログインしたまま」の cookie を作り直し、ログインの版を上げてほかの端末のセッションを切り（O-7）、
 * 信じた端末を全部消し、監査に 1 行書く。リンクを開いた端末を信じるのは呼ぶ側（tx の外・別の tx）。
 * 止めたログインと消したログインは、provider（active_eloquent）が引かないので決められない。ログインはさせない。
 */
final class OwnerPasswordReset
{
    /** broker の名前（config/auth.php） */
    private const string BROKER = 'kitchen_accounts';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TrustedDevices $devices,
    ) {}

    /**
     * 決め直す。決めたら、そのアカウント（書いた後の行）。token が違う・期限が切れた・止めてあるときは null（何も書かない）。
     */
    public function reset(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): ?KitchenAccount
    {
        $broker = self::broker();

        /** @var KitchenAccount|null $done */
        $done = null;

        DB::transaction(function () use ($broker, $email, $token, $password, &$done): void {
            $broker->reset(
                ['email' => $email, 'token' => $token, 'password' => $password],
                function (CanResetPassword $user, string $password) use ($broker, $token, &$done): void {
                    if (! $user instanceof KitchenAccount) {
                        throw new LogicException('店のオーナーの broker の利用者の形が違います。');
                    }

                    $target = KitchenAccount::query()->lockForUpdate()->find($user->id);

                    // 同じ token が同時に 2 回使われたら、後の側は鍵を待つ間に先の側が token を消している。
                    // 確かめた後に止められたときも断る（token は broker が消す）
                    if ($target === null || ! $broker->tokenExists($target, $token) || $target->disabled_at !== null) {
                        return;
                    }

                    // password の cast がハッシュにする。「ログインしたまま」の cookie は作り直して使えなくする。
                    // ログインの版を上げ、ほかの端末のセッションも切る（O-7・App\Auth\KitchenLoginVersion）
                    $target->forceFill([
                        'password' => $password,
                        'remember_token' => Str::random(60),
                        'login_version' => $target->login_version + 1,
                    ]);
                    $target->save();

                    $this->devices->forgetAll($target);

                    // token・メール・パスワードは metadata に書かない
                    $this->audit->write(
                        ActorType::KitchenOwner,
                        $target->id,
                        'kitchen_account.password_reset',
                        'kitchen_account',
                        $target->id,
                        ['detail' => ['kitchenId' => $target->kitchen_id]],
                    );

                    $done = $target;
                },
            );
        });

        return $done;
    }

    /** tokenExists は契約（Contracts の PasswordBroker）に無いので、具象の型にそろえる */
    private static function broker(): PasswordBroker
    {
        $broker = Password::broker(self::BROKER);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('再設定の broker の形が違います。');
        }

        return $broker;
    }
}
