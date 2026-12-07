<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 運営者の店の一覧・詳細・オーナーの連絡先（設計書 §13-2・§6-1 O-16）。

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

/**
 * 決まった状態の店を作る（CHECK に合う時刻と認めた道を添える）。
 *
 * @param  array<string, mixed>  $attributes
 */
function opsKitchen(KitchenStatus $status, array $attributes = []): Kitchen
{
    $extra = match ($status) {
        KitchenStatus::Approved => ['approved_via' => ApprovedVia::Auto],
        KitchenStatus::Suspended => ['approved_via' => ApprovedVia::Auto, 'suspended_at' => CarbonImmutable::parse('2026-12-02 01:00:00')],
        default => [],
    };

    return Kitchen::factory()->create(['status' => $status, ...$extra, ...$attributes]);
}

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('新しい順に並べる', function (): void {
        Kitchen::factory()->create(['name' => '古い弁当', 'created_at' => CarbonImmutable::parse('2026-11-01 00:00:00')]);
        Kitchen::factory()->create(['name' => '新しい弁当', 'created_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);
        Kitchen::factory()->create(['name' => '中ほどの弁当', 'created_at' => CarbonImmutable::parse('2026-11-10 00:00:00')]);

        $this->get('/ops/kitchens')
            ->assertOk()
            ->assertSeeInOrder(['新しい弁当', '中ほどの弁当', '古い弁当']);
    });

    it('published_at のある :dataset の店は公開かどうかを出す', function (KitchenStatus $status, string $shown, string $hidden): void {
        opsKitchen($status, ['name' => '公開の弁当', 'published_at' => CarbonImmutable::parse('2026-12-01 01:00:00')]);

        $this->get('/ops/kitchens')->assertOk()->assertSee($shown)->assertDontSee($hidden);
    })->with([
        // 止めている店は published_at があっても公開していない
        'SUSPENDED' => [KitchenStatus::Suspended, '公開していない', '公開中'],
    ]);
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('店の情報・状態・取り決めと許可と保険の有無を出す', function (): void {
        $kitchen = opsKitchen(KitchenStatus::Approved, [
            'name' => 'おんたけ弁当',
            'notify_email' => 'order@ontake.example.jp',
            'phone' => '0264-00-1234',
            'prefecture' => 20,
            'address' => '木曽郡木曽町福島 1-1',
            'agreement_version' => '2026-12',
            'permit_no' => '長野第 123 号',
        ]);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertSee('<h1>おんたけ弁当</h1>', false)
            ->assertSee('<span class="state state--done">公開できる</span>', false)
            ->assertSee('order@ontake.example.jp')
            ->assertSee('0264-00-1234')
            ->assertSee('長野県木曽郡木曽町福島 1-1')
            ->assertSeeInOrder([
                '取り決めの版', 'あり',
                '取り決めを結んだ日', 'なし',
                '営業許可の番号', 'あり',
                '営業許可の期限', 'なし',
                '保険を確かめた日', 'なし',
            ])
            ->assertSee('action="'.route('ops.kitchens.owner_contact', $kitchen).'"', false)
            ->assertSee('オーナーの連絡先を見る');
    });

    it('GET ではオーナーの連絡先を出さず、監査も書かない', function (): void {
        $kitchen = Kitchen::factory()->create();
        KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id, 'owner_name' => '木曽 花子', 'owner_phone' => '090-9999-0000']);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertDontSee('木曽 花子')
            ->assertDontSee('090-9999-0000');

        expect(AuditLog::query()->count())->toBe(0);
    });
});

describe('オーナーの連絡先', function (): void {
    beforeEach(function (): void {
        $this->kitchen = Kitchen::factory()->create(['name' => '連絡の弁当']);
        KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id, 'owner_name' => '木曽 花子', 'owner_phone' => '090-9999-0000']);
        $this->actingAs($this->operator, 'operator');
    });

    it('見ると監査を 1 行書き、氏名と電話をその場の画面に出す', function (): void {
        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertOk()
            ->assertSee('木曽 花子')
            ->assertSee('090-9999-0000')
            ->assertDontSee('オーナーの連絡先を見る')
            // PII を載せた返事は残させない
            ->assertHeader('Cache-Control', 'no-store, private');

        // PII を session に置かない
        expect(json_encode(session()->all(), JSON_UNESCAPED_UNICODE))->not->toContain('木曽 花子');

        $logs = AuditLog::query()->get();
        expect($logs)->toHaveCount(1);

        $log = $logs->firstOrFail();
        expect($log->actor_type)->toBe(ActorType::Operator)
            ->and($log->actor_id)->toBe($this->operator->id)
            ->and($log->action)->toBe('kitchen.owner_contact_viewed')
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            // metadata に PII を書かない
            ->and($log->metadata)->toBeNull();
    });

    it('監査が書けないときは氏名も電話も出さない', function (): void {
        config(['app.debug' => false]);
        AuditLog::creating(static function (): never {
            throw new RuntimeException('監査を書けません。');
        });

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertStatus(500)
            ->assertDontSee('木曽 花子')
            ->assertDontSee('090-9999-0000');

        expect(AuditLog::query()->count())->toBe(0);
    });

    it('別の店のオーナーの連絡先は出さない', function (): void {
        $other = Kitchen::factory()->create();
        KitchenAccount::factory()->create(['kitchen_id' => $other->id, 'owner_name' => '別の 太郎', 'owner_phone' => '080-1111-2222']);

        $this->post("/ops/kitchens/{$this->kitchen->id}/owner-contact")
            ->assertOk()
            ->assertSee('木曽 花子')
            ->assertDontSee('別の 太郎')
            ->assertDontSee('080-1111-2222');
    });

    it('消したログインのオーナーは氏名も電話も「なし」と出し、監査は書く', function (): void {
        $left = Kitchen::factory()->create();
        KitchenAccount::factory()->create([
            'kitchen_id' => $left->id,
            'owner_name' => '消した 三郎',
            'owner_phone' => '070-5555-6666',
            'deleted_at' => CarbonImmutable::parse('2026-11-25 00:00:00'),
        ]);

        $this->post("/ops/kitchens/{$left->id}/owner-contact")
            ->assertOk()
            ->assertDontSee('消した 三郎')
            ->assertDontSee('070-5555-6666')
            ->assertSeeInOrder(['氏名', 'なし', '電話', 'なし']);

        expect(AuditLog::query()->where('target_id', (string) $left->id)->count())->toBe(1);
    });
});
