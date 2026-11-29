<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenSignup;
use App\Models\Operator;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Models\User;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 日時の列は UTC で書き、DATE の列は渡した日のまま書く（設計書 §8）。
| テストの DB の時間帯は本番と同じ JST。接続は UTC（+00:00）。
*/

// 登録のリンクの 1 行（factory が無いので、ここで作る）
function utcSignup(array $attributes = []): KitchenSignup
{
    $signup = new KitchenSignup;
    $signup->forceFill(array_merge([
        'email' => 'signup@example.jp',
        'token_hash' => str_repeat('a', 64),
        'consent_version' => '2026-12-01',
        'consent_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
        'expires_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC'),
    ], $attributes))->save();

    return $signup;
}

// 監査の 1 行（作る所は AuditLogger だけなので、ここでは直に作る）
function utcAuditLog(array $attributes = []): AuditLog
{
    $log = new AuditLog;
    $log->forceFill(array_merge([
        'actor_type' => ActorType::Cron,
        'action' => 'test.utc',
        'created_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
    ], $attributes))->save();

    return $log;
}

it('JST の時刻を渡しても、:dataset には UTC で書き、読むと同じ時刻に戻る', function (Closure $create, string $table, string $column, string $expected): void {
    // JST の 2026-12-10 00:00:00.123456 は UTC の 2026-12-09 15:00:00.123456
    $jst = CarbonImmutable::parse('2026-12-10 00:00:00.123456', 'Asia/Tokyo');

    /** @var Model $model */
    $model = $create($column, $jst);

    expect(DB::table($table)->where('id', $model->getKey())->value($column))->toBe($expected);

    $read = $model::query()->findOrFail($model->getKey())->getAttribute($column);
    expect($read)->toBeInstanceOf(DateTimeInterface::class)
        ->and(CarbonImmutable::instance($read)->utc()->format('Y-m-d H:i:s.u'))->toBe(CarbonImmutable::parse($expected, 'UTC')->format('Y-m-d H:i:s.u'));
})->with([
    'kitchens.published_at' => [fn (string $c, $v) => Kitchen::factory()->create(['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, $c => $v]), 'kitchens', 'published_at', '2026-12-09 15:00:00.123456'],
    'kitchen_accounts.last_login_at' => [fn (string $c, $v) => KitchenAccount::factory()->create([$c => $v]), 'kitchen_accounts', 'last_login_at', '2026-12-09 15:00:00.123456'],
    'kitchen_signups.expires_at' => [fn (string $c, $v) => utcSignup([$c => $v]), 'kitchen_signups', 'expires_at', '2026-12-09 15:00:00.123456'],
    'operators.last_login_at' => [fn (string $c, $v) => Operator::factory()->create([$c => $v]), 'operators', 'last_login_at', '2026-12-09 15:00:00.123456'],
    'audit_logs.created_at' => [fn (string $c, $v) => utcAuditLog([$c => $v]), 'audit_logs', 'created_at', '2026-12-09 15:00:00.123456'],
    'sellers.valid_from' => [fn (string $c, $v) => Seller::factory()->create([$c => $v]), 'sellers', 'valid_from', '2026-12-09 15:00:00.123456'],
    'sites.stopped_at' => [fn (string $c, $v) => Site::factory()->create([$c => $v]), 'sites', 'stopped_at', '2026-12-09 15:00:00.123456'],
    'site_qrs.issued_at' => [fn (string $c, $v) => SiteQr::factory()->create([$c => $v]), 'site_qrs', 'issued_at', '2026-12-09 15:00:00.123456'],
    // users の列は TIMESTAMP（秒まで）
    'users.email_verified_at' => [fn (string $c, $v) => User::factory()->create([$c => $v]), 'users', 'email_verified_at', '2026-12-09 15:00:00'],
]);

it('時差つきの文字列で渡しても、日時の列には UTC で書く', function (): void {
    $site = Site::factory()->create(['stopped_at' => '2026-12-10T00:00:00+09:00']);

    expect(DB::table('sites')->where('id', $site->id)->value('stopped_at'))->toBe('2026-12-09 15:00:00.000000');
});

it('JST の時刻で書いた created_at・updated_at・deleted_at も UTC で入る', function (): void {
    $jst = CarbonImmutable::parse('2026-12-10 08:00:00', 'Asia/Tokyo');
    $kitchen = Kitchen::factory()->create(['created_at' => $jst, 'updated_at' => $jst]);

    $row = (array) DB::table('kitchens')->where('id', $kitchen->id)->first();
    expect($row['created_at'])->toBe('2026-12-09 23:00:00.000000')
        ->and($row['updated_at'])->toBe('2026-12-09 23:00:00.000000');

    StateWrites::run(fn () => $kitchen->forceFill(['deleted_at' => $jst])->save());

    expect(DB::table('kitchens')->where('id', $kitchen->id)->value('deleted_at'))->toBe('2026-12-09 23:00:00.000000');
});

it('JST の時計で進めても、本体の書く created_at・updated_at は UTC で入る', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00:00', 'Asia/Tokyo'));

    $operator = Operator::factory()->create();

    $row = (array) DB::table('operators')->where('id', $operator->id)->first();
    expect($row['created_at'])->toBe('2026-12-09 23:00:00.000000')
        ->and($row['updated_at'])->toBe('2026-12-09 23:00:00.000000');
});

it('DATE の列（:dataset）は、JST の時刻を渡しても日がずれない', function (string $column): void {
    // JST の 2026-12-10 00:00 は UTC では 12-09。DATE の列には 12-10 のまま書く
    $kitchen = Kitchen::factory()->create([$column => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

    expect(DB::table('kitchens')->where('id', $kitchen->id)->value($column))->toBe('2026-12-10');
    expect(Kitchen::query()->findOrFail($kitchen->id)->getAttribute($column)?->format('Y-m-d'))->toBe('2026-12-10');
})->with(['permit_expires_on', 'agreement_signed_at', 'insurance_confirmed_at']);

it('DATE の列に日の文字列を渡すと、その日のまま書く', function (): void {
    $kitchen = Kitchen::factory()->create(['permit_expires_on' => '2027-03-31']);

    expect(DB::table('kitchens')->where('id', $kitchen->id)->value('permit_expires_on'))->toBe('2027-03-31');
});

it('JST の時刻で足した版は、その時刻から current になる', function (): void {
    $first = Seller::factory()->create(['valid_from' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')]);
    $second = Seller::factory()->create(['valid_from' => CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo')]);

    expect(Seller::current(CarbonImmutable::parse('2026-12-09 23:59:59.999999', 'Asia/Tokyo'))?->id)->toBe($first->id)
        ->and(Seller::current(CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo'))?->id)->toBe($second->id);
});

it('NULL はそのまま NULL で書く', function (): void {
    $site = Site::factory()->create(['stopped_at' => null]);
    $kitchen = Kitchen::factory()->create(['permit_expires_on' => null]);

    expect(DB::table('sites')->where('id', $site->id)->value('stopped_at'))->toBeNull();
    expect(DB::table('kitchens')->where('id', $kitchen->id)->value('permit_expires_on'))->toBeNull();
});
