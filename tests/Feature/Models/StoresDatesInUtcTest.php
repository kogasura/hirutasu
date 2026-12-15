<?php

declare(strict_types=1);

use App\Models\KitchenSignup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 日時の列は UTC で書く（設計書 §8）。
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

it('JST の時刻を渡しても、:dataset には UTC で書き、読むと同じ時刻に戻る', function (Closure $create, string $table, string $column, string $expected): void {
    // 期限は作った時刻より後でなければ CHECK が断るので、今を期限の前に固定する（流す日で落ちないように）
    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'));

    // JST の 2026-12-10 00:00:00.123456 は UTC の 2026-12-09 15:00:00.123456
    $jst = CarbonImmutable::parse('2026-12-10 00:00:00.123456', 'Asia/Tokyo');

    /** @var Model $model */
    $model = $create($column, $jst);

    expect(DB::table($table)->where('id', $model->getKey())->value($column))->toBe($expected);

    $read = $model::query()->findOrFail($model->getKey())->getAttribute($column);
    expect($read)->toBeInstanceOf(DateTimeInterface::class)
        ->and(CarbonImmutable::instance($read)->utc()->format('Y-m-d H:i:s.u'))->toBe(CarbonImmutable::parse($expected, 'UTC')->format('Y-m-d H:i:s.u'));
})->with([
    'kitchen_signups.expires_at' => [fn (string $c, $v) => utcSignup([$c => $v]), 'kitchen_signups', 'expires_at', '2026-12-09 15:00:00.123456'],
]);
