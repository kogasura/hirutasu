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
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 運営者が店を止める・再開する（設計書 §6-1 O-6・§5-3・Q-20）。

/**
 * 決まった状態の店を作る（CHECK に合う時刻と認めた道を添える）。
 *
 * @param  array<string, mixed>  $attributes
 */
function ksusKitchen(KitchenStatus $status, array $attributes = []): Kitchen
{
    $extra = match ($status) {
        KitchenStatus::Approved => ['approved_via' => ApprovedVia::Auto, 'published_at' => CarbonImmutable::parse('2026-12-01 01:00:00')],
        KitchenStatus::Suspended => [
            'approved_via' => ApprovedVia::Auto,
            'published_at' => CarbonImmutable::parse('2026-12-01 01:00:00'),
            'suspended_at' => CarbonImmutable::parse('2026-12-02 01:00:00'),
        ],
        default => [],
    };

    return Kitchen::factory()->create(['status' => $status, ...$extra, ...$attributes]);
}

/**
 * 店の監査の行（古い順）。
 *
 * @return list<AuditLog>
 */
function ksusAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'kitchen')->orderBy('id')->get()->all();
}

/** 店の今の状態と時刻を、比べやすい形で */
function ksusState(Kitchen $kitchen): array
{
    $fresh = Kitchen::query()->findOrFail($kitchen->id);

    return [
        'status' => $fresh->status,
        'suspended_at' => $fresh->suspended_at?->utc()->format('Y-m-d H:i:s'),
        'published_at' => $fresh->published_at?->utc()->format('Y-m-d H:i:s'),
        'approved_via' => $fresh->approved_via,
    ];
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

describe('ログイン', function (): void {
    it('運営者でなければ運営者のログインへ戻し、何も変えない', function (?string $who, string $suffix): void {
        $status = $suffix === '/resume' ? KitchenStatus::Suspended : KitchenStatus::Approved;
        $kitchen = ksusKitchen($status);
        $before = ksusState($kitchen);

        if ($who === 'kitchen') {
            $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]), 'kitchen');
        }

        $this->post("/ops/kitchens/{$kitchen->id}{$suffix}")->assertRedirect('/ops/login');

        expect(ksusState($kitchen))->toBe($before)
            ->and(ksusAudits())->toBe([]);
    })->with([
        'ログインしていない' => [null],
        '店のオーナー（kitchen の guard）' => ['kitchen'],
    ])->with(['/suspend', '/resume']);
});

describe('止める・再開', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('止めると SUSPENDED と suspended_at を立て、監査を 1 行書く。公開と認めた道は触らない。ほかの店は変えない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);
        $other = ksusKitchen(KitchenStatus::Approved);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 03:04:05', 'UTC'));

        $this->post("/ops/kitchens/{$kitchen->id}/suspend")
            ->assertRedirect("/ops/kitchens/{$kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-suspension'
                && $notice['text'] === '店を止めました'
                && $notice['tone'] === 'quiet');

        expect(ksusState($kitchen))->toBe([
            'status' => KitchenStatus::Suspended,
            'suspended_at' => '2026-12-10 03:04:05',
            'published_at' => '2026-12-01 01:00:00',
            'approved_via' => ApprovedVia::Auto,
        ]);

        $audits = ksusAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('kitchen.suspended')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $kitchen->id)
            ->and($audits[0]->metadata)->toBeNull()
            ->and(ksusState($other)['status'])->toBe(KitchenStatus::Approved);
    });

    it('再開すると APPROVED に戻し、suspended_at を外し、監査を 1 行書く。公開は触らない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Suspended);
        $other = ksusKitchen(KitchenStatus::Suspended);

        $this->post("/ops/kitchens/{$kitchen->id}/resume")
            ->assertRedirect("/ops/kitchens/{$kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-suspension'
                && $notice['text'] === '店を再開しました'
                && $notice['tone'] === 'ok');

        expect(ksusState($kitchen))->toBe([
            'status' => KitchenStatus::Approved,
            'suspended_at' => null,
            'published_at' => '2026-12-01 01:00:00',
            'approved_via' => ApprovedVia::Auto,
        ]);

        $audits = ksusAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('kitchen.resumed')
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $kitchen->id)
            ->and($audits[0]->metadata)->toBeNull()
            ->and(ksusState($other)['status'])->toBe(KitchenStatus::Suspended);
    });

    it('止めてある店をもう一度止めると「もう止めてあります」と出し、行も監査も書かない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Suspended);
        $before = ksusState($kitchen);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 05:00:00', 'UTC'));

        $this->post("/ops/kitchens/{$kitchen->id}/suspend")
            ->assertRedirect("/ops/kitchens/{$kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-suspension' && $notice['text'] === 'もう止めてあります');

        expect(ksusState($kitchen))->toBe($before)
            ->and(ksusAudits())->toBe([]);
    });

    it('始めている店を再開すると「もう再開してあります」と出し、行も監査も書かない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);
        $before = ksusState($kitchen);

        $this->post("/ops/kitchens/{$kitchen->id}/resume")
            ->assertRedirect("/ops/kitchens/{$kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-suspension' && $notice['text'] === 'もう再開してあります');

        expect(ksusState($kitchen))->toBe($before)
            ->and(ksusAudits())->toBe([]);
    });

    it('止めてから再開すると、監査は 2 行（止めた・再開した）', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);

        $this->post("/ops/kitchens/{$kitchen->id}/suspend")->assertRedirect();
        $this->post("/ops/kitchens/{$kitchen->id}/resume")->assertRedirect();

        expect(array_map(fn (AuditLog $log): string => $log->action, ksusAudits()))->toBe(['kitchen.suspended', 'kitchen.resumed'])
            ->and(ksusState($kitchen)['status'])->toBe(KitchenStatus::Approved);
    });

    it(':dataset の店は止めも再開もできず、断りを出し、行も監査も書かない', function (KitchenStatus $status, string $suffix, string $text): void {
        $kitchen = ksusKitchen($status);
        $before = ksusState($kitchen);

        $this->post("/ops/kitchens/{$kitchen->id}{$suffix}")
            ->assertRedirect("/ops/kitchens/{$kitchen->id}")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-suspension'
                && $notice['text'] === $text
                && $notice['tone'] === 'alert');

        expect(ksusState($kitchen))->toBe($before)
            ->and(ksusAudits())->toBe([]);
    })->with([
        'DRAFT を止める' => [KitchenStatus::Draft, '/suspend', 'この店は止められません'],
        'DRAFT を再開する' => [KitchenStatus::Draft, '/resume', 'この店は再開できません'],
        'PENDING_REVIEW を止める' => [KitchenStatus::PendingReview, '/suspend', 'この店は止められません'],
        'REJECTED を再開する' => [KitchenStatus::Rejected, '/resume', 'この店は再開できません'],
    ]);

    it('無い店・消した店・数字でない id は 404', function (string $suffix): void {
        $deleted = ksusKitchen(KitchenStatus::Approved, ['deleted_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);
        $kitchen = ksusKitchen(KitchenStatus::Approved);

        $this->post("/ops/kitchens/999999{$suffix}")->assertNotFound();
        $this->post("/ops/kitchens/{$deleted->id}{$suffix}")->assertNotFound();
        $this->post("/ops/kitchens/{$kitchen->id}abc{$suffix}")->assertNotFound();

        expect(ksusAudits())->toBe([]);
    })->with(['/suspend', '/resume']);
});

describe('詳細の画面', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('始めている店には「店を止める」を 2 回押す形で出し、再開は出さない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertSee('action="'.route('ops.kitchens.suspend', $kitchen).'"', false)
            ->assertSee('data-label="店を止める"', false)
            ->assertSee('data-confirm="もう一度押すと止めます"', false)
            ->assertDontSee('action="'.route('ops.kitchens.resume', $kitchen).'"', false);
    });

    it('止めた店には「店を再開する」を出し、止めるは出さない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Suspended);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertSee('<span class="state state--alert">止めている</span>', false)
            ->assertSee('action="'.route('ops.kitchens.resume', $kitchen).'"', false)
            ->assertSee('data-label="店を再開する"', false)
            ->assertSee('data-confirm="もう一度押すと再開します"', false)
            ->assertDontSee('action="'.route('ops.kitchens.suspend', $kitchen).'"', false);
    });

    it('始める前の店には、止めるも再開も出さない', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Draft);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertDontSee('action="'.route('ops.kitchens.suspend', $kitchen).'"', false)
            ->assertDontSee('action="'.route('ops.kitchens.resume', $kitchen).'"', false);
    });

    it('止めた後の詳細に、止めた知らせを出す', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);

        $this->followingRedirects()
            ->post("/ops/kitchens/{$kitchen->id}/suspend")
            ->assertOk()
            ->assertSee('店を止めました')
            ->assertSee('action="'.route('ops.kitchens.resume', $kitchen).'"', false);
    });
});

describe('止めた店のオーナー', function (): void {
    it('オーナーはログインしたまま入れ、今日の画面に「お店は止められています」と出る', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);

        $this->actingAs($this->operator, 'operator')
            ->post("/ops/kitchens/{$kitchen->id}/suspend")
            ->assertRedirect();

        $this->actingAs($owner, 'kitchen');

        // お店の画面のいまのお店は D-62 で外したので、止められていることは今日の画面で出す
        $this->get('/kitchen')
            ->assertOk()
            ->assertSee('お店は止められています');
        $this->get('/kitchen/shop')->assertOk();

        // 店を止めても、オーナーのログインは止めない（O-7 は別の操作）
        expect($owner->refresh()->disabled_at)->toBeNull();
    });
});

describe('CSRF', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');

        // テストの間は CSRF の検査が外れるので、外れない形に差し替える
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    });

    it('token の無い送信は 419 で断り、何も変えない', function (string $suffix): void {
        $status = $suffix === '/resume' ? KitchenStatus::Suspended : KitchenStatus::Approved;
        $kitchen = ksusKitchen($status);
        $before = ksusState($kitchen);

        $this->post("/ops/kitchens/{$kitchen->id}{$suffix}")->assertStatus(419);

        expect(ksusState($kitchen))->toBe($before)
            ->and(ksusAudits())->toBe([]);
    })->with(['/suspend', '/resume']);

    it('token が合えば通る', function (): void {
        $kitchen = ksusKitchen(KitchenStatus::Approved);

        $this->withSession(['_token' => 'test-token'])
            ->post("/ops/kitchens/{$kitchen->id}/suspend", ['_token' => 'test-token'])
            ->assertRedirect("/ops/kitchens/{$kitchen->id}");

        expect(ksusState($kitchen)['status'])->toBe(KitchenStatus::Suspended);
    });
});
