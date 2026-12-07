<?php

declare(strict_types=1);

use App\Services\Kitchen\KitchenSignupPruner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * 登録の行を 1 つ足す。期限は作ってから 24 時間。
 */
function insertSignupForPrune(string $email, CarbonImmutable $expiresAt, ?CarbonImmutable $usedAt = null): void
{
    $createdAt = $expiresAt->subDay();

    DB::table('kitchen_signups')->insert([
        'email' => $email,
        'token_hash' => hash('sha256', $email),
        'consent_version' => '2026-12-01',
        'consent_at' => $createdAt->format('Y-m-d H:i:s.u'),
        'expires_at' => $expiresAt->format('Y-m-d H:i:s.u'),
        'used_at' => $usedAt?->format('Y-m-d H:i:s.u'),
        'created_at' => $createdAt->format('Y-m-d H:i:s.u'),
    ]);
}

/**
 * @return list<string>
 */
function remainingSignupEmailsAfterPrune(): array
{
    /** @var list<string> */
    return DB::table('kitchen_signups')->orderBy('email')->pluck('email')->all();
}

it('期限から 1 日を過ぎた行だけを、使った行も使っていない行も消す', function (): void {
    $now = CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC');

    insertSignupForPrune('a-unused-old@example.com', $now->subDays(2));
    insertSignupForPrune('b-used-old@example.com', $now->subDays(2), $now->subDays(2)->subHour());
    insertSignupForPrune('c-under-a-day@example.com', $now->subDay()->addSecond());
    insertSignupForPrune('d-before-expiry@example.com', $now->addHour());
    insertSignupForPrune('e-used-before-expiry@example.com', $now->addHour(), $now->subMinute());

    $deleted = app(KitchenSignupPruner::class)->prune($now, microtime(true) + 50);

    expect($deleted)->toBe(2)
        ->and(remainingSignupEmailsAfterPrune())->toBe([
            'c-under-a-day@example.com',
            'd-before-expiry@example.com',
            'e-used-before-expiry@example.com',
        ]);
});

it('境目: 期限からちょうど 1 日の行は消し、1 マイクロ秒足りない行は残す（今の時刻は UTC に直して比べる）', function (string $tz): void {
    $now = CarbonImmutable::parse('2026-12-10 03:00:00.500000', 'UTC');

    insertSignupForPrune('exactly@example.com', $now->subDay());
    insertSignupForPrune('just-under@example.com', $now->subDay()->addMicrosecond());

    $deleted = app(KitchenSignupPruner::class)->prune($now->setTimezone($tz), microtime(true) + 50);

    expect($deleted)->toBe(1)
        ->and(remainingSignupEmailsAfterPrune())->toBe(['just-under@example.com']);
})->with(['JST で渡す' => ['Asia/Tokyo']]);

it('hirutasu:kitchen-signups-prune は今の時刻で消し、消した数を出す', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
    $now = CarbonImmutable::now('UTC');

    insertSignupForPrune('old@example.com', $now->subDays(2));
    insertSignupForPrune('keep@example.com', $now->subHours(23));

    $this->artisan('hirutasu:kitchen-signups-prune')
        ->expectsOutput('期限の切れた登録の行を 1 行消しました。')
        ->assertSuccessful();

    expect(remainingSignupEmailsAfterPrune())->toBe(['keep@example.com']);
});
