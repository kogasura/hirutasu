<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * 業務の tx の中で 1 行書く。
 *
 * @param  array<string, mixed>  $metadata
 */
function writeAuditInTx(array $metadata): AuditLog
{
    return DB::transaction(fn (): AuditLog => app(AuditLogger::class)->write(
        ActorType::Operator,
        1,
        'kitchen.suspend',
        'kitchen',
        10,
        $metadata,
    ));
}

it('tx の外で書くと LogicException で、行ができない', function (): void {
    // RefreshDatabase はテストを 1 つのトランザクションで包むので、そのままでは「tx の外」を作れない。
    // そのトランザクションを一度戻し、後で張り直す（テストの後始末が戻せるように）。
    DB::rollBack();

    try {
        expect(DB::transactionLevel())->toBe(0);

        expect(fn () => app(AuditLogger::class)->write(ActorType::Cron, null, 'retention.run'))
            ->toThrow(LogicException::class);

        expect(DB::table('audit_logs')->count())->toBe(0);
    } finally {
        DB::beginTransaction();
    }
});

it('tx の中で書けて、列が入る（時刻は PHP で決めた UTC）', function (): void {
    // アプリのタイムゾーンを JST にしても、UTC で書くことを見る
    date_default_timezone_set('Asia/Tokyo');
    config(['app.timezone' => 'Asia/Tokyo']);

    try {
        // JST の 12:00:00.123456 は UTC の 03:00:00.123456
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:00.123456', 'Asia/Tokyo'));

        $metadata = [
            'event' => 'updated',
            'eventId' => 'evt_1',
            'detail' => ['fields' => ['price'], 'count' => 2, 'before' => ['price' => 500]],
        ];

        $log = DB::transaction(fn (): AuditLog => app(AuditLogger::class)->write(
            ActorType::KitchenOwner,
            42,
            'menu.update',
            'menu_item',
            987,
            $metadata,
        ));

        $row = DB::table('audit_logs')->where('id', $log->id)->first();

        expect($row)->not->toBeNull()
            ->and($row->actor_type)->toBe('KITCHEN_OWNER')
            ->and($row->actor_id)->toBe(42)
            ->and($row->action)->toBe('menu.update')
            ->and($row->target_type)->toBe('menu_item')
            ->and($row->target_id)->toBe('987')
            // MySQL の JSON はキーの順を並べ替えるので、順は比べない
            ->and(json_decode($row->metadata, true))->toEqual($metadata)
            ->and($row->created_at)->toBe('2026-11-29 03:00:00.123456');

        $fresh = AuditLog::query()->findOrFail($log->id);

        expect($fresh->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($fresh->created_at->format('Y-m-d H:i:s.u'))->toBe('2026-11-29 03:00:00.123456');
    } finally {
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
    }
});

it('実行者の id・対象・metadata は無くても書ける（Webhook・cron など）', function (): void {
    $log = DB::transaction(fn (): AuditLog => app(AuditLogger::class)->write(ActorType::Webhook, null, 'stripe.event'));

    $row = DB::table('audit_logs')->where('id', $log->id)->first();

    expect($row)->not->toBeNull()
        ->and($row->actor_type)->toBe('WEBHOOK')
        ->and($row->actor_id)->toBeNull()
        ->and($row->target_type)->toBeNull()
        ->and($row->target_id)->toBeNull()
        ->and($row->metadata)->toBeNull();
});

it('tx を戻すと監査の行も消える（業務ごと戻る）', function (): void {
    expect(function (): void {
        DB::transaction(function (): void {
            app(AuditLogger::class)->write(ActorType::Guest, null, 'order.create', 'order', 'ord_1');

            throw new RuntimeException('業務が落ちた');
        });
    })->toThrow(RuntimeException::class, '業務が落ちた');

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('metadata の一番上に event・eventId・detail 以外のキーがあれば InvalidArgumentException', function (array $metadata): void {
    expect(fn () => writeAuditInTx($metadata))->toThrow(InvalidArgumentException::class);

    expect(DB::table('audit_logs')->count())->toBe(0);
})->with([
    '知らないキー' => [['event' => 'x', 'count' => 1]],
    '大小が違う' => [['Event' => 'x']],
    'eventid（小文字）' => [['eventid' => 'x']],
    '数のキー' => [['x']],
]);

it('どの深さでも PII・IP のキーがあれば InvalidArgumentException', function (array $metadata): void {
    expect(fn () => writeAuditInTx($metadata))->toThrow(InvalidArgumentException::class);

    expect(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'ip' => [['detail' => ['ip' => '192.0.2.1']]],
    'IP_ADDRESS' => [['detail' => ['IP_ADDRESS' => '192.0.2.1']]],
    'ipAddress' => [['detail' => ['ipAddress' => '192.0.2.1']]],
    'ip-address' => [['detail' => ['ip-address' => '192.0.2.1']]],
    'email' => [['detail' => ['email' => 'a@example.com']]],
    'E-Mail' => [['detail' => ['E-Mail' => 'a@example.com']]],
    'mail' => [['detail' => ['mail' => 'a@example.com']]],
    'phone' => [['detail' => ['Phone' => '0312345678']]],
    'tel' => [['detail' => ['TEL' => '0312345678']]],
    'nickname' => [['detail' => ['nick_name' => 'たろう']]],
    'name' => [['detail' => ['Name' => 'たろう']]],
    'address' => [['detail' => ['address' => '東京都']]],
    'userAgent' => [['detail' => ['userAgent' => 'Mozilla']]],
    'User-Agent' => [['detail' => ['User-Agent' => 'Mozilla']]],
    '深い所' => [['detail' => ['before' => ['owner' => ['phone' => '0312345678']]]]],
    'リストの中' => [['detail' => ['changes' => [['field' => 'price'], ['email' => 'a@example.com']]]]],
    // 物の中のキーも、JSON にして書かれるので見る
    'stdClass の中' => [['detail' => (object) ['email' => 'a@example.com', 'ip' => '192.0.2.1']]],
    'Collection の中' => [fn (): array => ['detail' => collect(['phone' => '0312345678'])]],
    'モデルの中' => [fn (): array => ['detail' => new User(['name' => 'たろう', 'email' => 'a@example.com'])]],
]);

it('監査の行は書き換えられない', function (): void {
    $log = writeAuditInTx(['event' => 'x']);

    $log->action = 'changed';

    expect(fn () => $log->save())->toThrow(LogicException::class);

    expect(DB::table('audit_logs')->where('id', $log->id)->value('action'))->toBe('kitchen.suspend');
});

it('監査の行は消せない', function (): void {
    $log = writeAuditInTx(['event' => 'x']);

    expect(fn () => $log->delete())->toThrow(LogicException::class);

    expect(DB::table('audit_logs')->where('id', $log->id)->exists())->toBeTrue();
});

it('よくある組み合わせの PII と IP のキー（:dataset）も断る', function (string $key): void {
    DB::transaction(function () use ($key): void {
        expect(fn () => app(AuditLogger::class)->write(ActorType::Cron, null, 'test', metadata: ['detail' => [$key => 'x']]))
            ->toThrow(InvalidArgumentException::class);
    });
})->with(['phoneNumber', 'clientIp', 'userEmail', 'remote_addr', 'owner_name', 'guestNickname', 'emailAddress', 'mail_to_email', 'phone_no', 'ip_addr', 'x-forwarded-for', 'userName', 'fullName']);

it('業務のキー（:dataset）は通す', function (string $key): void {
    DB::transaction(function () use ($key): void {
        $log = app(AuditLogger::class)->write(ActorType::Cron, null, 'test', metadata: ['detail' => [$key => 'x']]);
        expect($log->exists)->toBeTrue();
    });
})->with(['kitchenName', 'itemName', 'zip', 'count']);

it('クエリビルダーの一括の書き換えと消しも止める', function (): void {
    DB::transaction(function (): void {
        app(AuditLogger::class)->write(ActorType::Cron, null, 'test');
    });

    $q = fn () => AuditLog::query()->where('action', 'test');
    expect(fn () => $q()->update(['action' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $q()->upsert([['id' => 1, 'action' => 'x']], ['id']))->toThrow(LogicException::class)
        ->and(fn () => $q()->delete())->toThrow(LogicException::class)
        ->and(fn () => $q()->forceDelete())->toThrow(LogicException::class)
        ->and(fn () => $q()->increment('actor_id'))->toThrow(LogicException::class)
        ->and(fn () => $q()->decrement('actor_id'))->toThrow(LogicException::class)
        ->and(fn () => $q()->incrementEach(['actor_id' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $q()->decrementEach(['actor_id' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $q()->touch('created_at'))->toThrow(LogicException::class)
        ->and(fn () => $q()->updateOrInsert(['action' => 'test'], ['action' => 'z']))->toThrow(LogicException::class)
        ->and(fn () => $q()->truncate())->toThrow(LogicException::class);
    expect(AuditLog::query()->where('action', 'test')->count())->toBe(1);
});
