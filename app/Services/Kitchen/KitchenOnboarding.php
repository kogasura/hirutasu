<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Services\Audit\AuditLogger;
use App\Support\Crypto\Tokens;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * 登録の続き（設計書 §11-4 の 5・6）。
 * リンクの token が使えるかを確かめ、パスワードを決めたら店（DRAFT）とオーナーのログインを作る。
 * token は 1 回きり。使えないときは、期限切れか使用済みかを分けずに null か false を返す。
 */
final class KitchenOnboarding
{
    public function __construct(
        private readonly Tokens $tokens,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * token がまだ使える（使っていない・期限の内）なら、その登録の行を返す。使えないなら null。
     * 確かめるだけで、使わない。
     */
    public function usableSignup(#[\SensitiveParameter] string $token): ?KitchenSignup
    {
        $signup = KitchenSignup::query()->where('token_hash', $this->tokens->hash($token))->first();

        return $signup !== null && self::usable($signup, CarbonImmutable::now('UTC')) ? $signup : null;
    }

    /**
     * token を使い、店とオーナーのログインを作る。1 つの tx で行う。
     * 使えない token・メールがもう使われているときは null を返す（行は何も増えない）。
     * 招待の行は同意をまだ取っていないので、ここで取った同意（今の版と今の時刻）を残し、招待の店名を店に入れる。
     *
     * @param  bool  $consented  同意のチェックが入っていたか。同意がまだの行だけで見る
     */
    public function complete(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, bool $consented): ?KitchenAccount
    {
        $hash = $this->tokens->hash($token);
        $now = CarbonImmutable::now('UTC');
        // ハッシュを作るのは重いので、行の鍵を持つ前に作る
        $hashedPassword = Hash::make($password);

        try {
            return DB::transaction(function () use ($hash, $now, $hashedPassword, $consented): ?KitchenAccount {
                // 同じ token で同時に決めても、行の鍵で順に確かめる
                $signup = KitchenSignup::query()->where('token_hash', $hash)->lockForUpdate()->first();

                if ($signup === null || ! self::usable($signup, $now)) {
                    return null;
                }

                // 同意なしで店を作らない（画面の側は WelcomeRequest が先に断る）
                if (self::needsConsent($signup) && ! $consented) {
                    return null;
                }

                // 同じメールで 2 つのロールを作らない（設計書 §4-2）
                if (KitchenAccount::emailTaken($signup->email) || Operator::emailTaken($signup->email)) {
                    return null;
                }

                $account = StateWrites::run(function () use ($signup, $hashedPassword, $now): KitchenAccount {
                    $kitchen = new Kitchen;
                    $kitchen->forceFill([
                        'name' => $signup->kitchen_name ?? '',
                        'status' => KitchenStatus::Draft,
                        'notify_email' => $signup->email,
                    ]);
                    $kitchen->save();

                    $account = new KitchenAccount;
                    $account->forceFill([
                        'kitchen_id' => $kitchen->id,
                        'email' => $signup->email,
                        'password' => $hashedPassword,
                        'consent_version' => $signup->consent_version ?? config()->string('hirutasu.consent.kitchen_version'),
                        'consent_at' => $signup->consent_at ?? $now,
                    ]);
                    $account->save();

                    return $account;
                });

                $signup->forceFill(['used_at' => $now]);
                $signup->save();

                // メール・token は metadata に書かない
                $this->audit->write(
                    ActorType::KitchenOwner,
                    $account->id,
                    'kitchen.signed_up',
                    'kitchen',
                    $account->kitchen_id,
                );

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            // 同じメールのアカウントが同時にできたときは、一意の索引に当たる。
            // 元の例外の文には SQL の値（メール）が入るので、外に出さない。
            return null;
        }
    }

    /** 同意をまだ取っていない行か（運営者の招待） */
    public static function needsConsent(KitchenSignup $signup): bool
    {
        return $signup->consent_at === null;
    }

    private static function usable(KitchenSignup $signup, CarbonImmutable $now): bool
    {
        return $signup->used_at === null && $signup->expires_at->greaterThan($now);
    }
}
