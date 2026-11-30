<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// 公開を出す・外す（設計書 §6-2 K-16・Q-44・§5-3）。状態は変えず、published_at だけを立てる・null にする。

/**
 * 状態の列を決めた店とオーナー。state は published（始めて公開している）・approved（始めたが公開していない）・
 * suspended（止められている）・suspended_published（止められた・公開の印は残る）・draft（始める前）。
 *
 * @return array{0: Kitchen, 1: KitchenAccount}
 */
function publishTestKitchen(string $state, string $name = 'おんたけ弁当'): array
{
    $now = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');
    $kitchen = Kitchen::factory()->create(['name' => $name]);
    $columns = match ($state) {
        'published' => ['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => $now],
        'approved' => ['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto],
        'suspended' => ['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => $now],
        'suspended_published' => ['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'published_at' => $now, 'suspended_at' => $now],
        'draft' => [],
    };

    if ($columns !== []) {
        StateWrites::run(fn (): bool => $kitchen->forceFill($columns)->save());
    }

    return [$kitchen, KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id])];
}

/**
 * kitchens の行を、DB の生の値で返す（比べる用）。
 *
 * @return array<string, mixed>
 */
function publishTestRow(Kitchen $kitchen): array
{
    return (array) DB::table('kitchens')->where('id', $kitchen->id)->first();
}

describe('出す・外す', function (): void {
    it('公開していない店（外した後の店と同じ形）が出すと published_at を立て、状態を変えず、監査に 1 行書く', function (): void {
        [$kitchen, $owner] = publishTestKitchen('approved');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 01:02:03.456789', 'UTC'));

        $this->actingAs($owner, 'kitchen')->post('/kitchen/shop/publish')
            ->assertRedirect(route('kitchen.shop'))
            ->assertSessionHas('notice', [
                'for' => 'shop-publish',
                'text' => 'お店を出しました',
                'undo' => route('kitchen.shop.unpublish'),
                'tone' => 'ok',
            ]);

        $fresh = $kitchen->fresh();
        expect($fresh?->published_at?->format('Y-m-d H:i:s.u'))->toBe('2026-12-02 01:02:03.456789')
            ->and($fresh?->status)->toBe(KitchenStatus::Approved)
            ->and($fresh?->approved_via)->toBe(ApprovedVia::Auto);

        $log = AuditLog::query()->sole();
        expect($log->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($log->actor_id)->toBe($owner->id)
            ->and($log->action)->toBe('kitchen.published')
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $kitchen->id)
            ->and($log->metadata)->toBeNull();
    });

    it('公開している店が外すと published_at を null にし、状態を変えず、監査に 1 行書く', function (): void {
        [$kitchen, $owner] = publishTestKitchen('published');

        $this->actingAs($owner, 'kitchen')->post('/kitchen/shop/unpublish')
            ->assertRedirect(route('kitchen.shop'))
            ->assertSessionHas('notice', [
                'for' => 'shop-publish',
                'text' => 'お店を休みにしました',
                'undo' => route('kitchen.shop.publish'),
                'tone' => 'quiet',
            ]);

        $fresh = $kitchen->fresh();
        expect($fresh?->published_at)->toBeNull()
            ->and($fresh?->status)->toBe(KitchenStatus::Approved);

        $log = AuditLog::query()->sole();
        expect($log->action)->toBe('kitchen.unpublished')
            ->and($log->actor_id)->toBe($owner->id)
            ->and($log->target_id)->toBe((string) $kitchen->id);
    });

    it('押し直し（:dataset）は行も監査も書かず、「取り消す」を出さない', function (string $state, string $path, string $text): void {
        [$kitchen, $owner] = publishTestKitchen($state);
        $before = publishTestRow($kitchen);
        $this->travel(5)->minutes();

        $this->actingAs($owner, 'kitchen')->post($path)
            ->assertRedirect(route('kitchen.shop'))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === $text && $notice['undo'] === null);

        expect(publishTestRow($kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '出している店が出す' => ['published', '/kitchen/shop/publish', 'もう出してあります'],
        '休んでいる店が外す' => ['approved', '/kitchen/shop/unpublish', 'もう休みにしてあります'],
    ]);

    it('JS が動かずチェックを変えずに「保存する」を押したとき（:dataset）は、口の向きでなく値で決め、行も監査も書かない', function (string $state, string $path, string $value, string $text): void {
        [$kitchen, $owner] = publishTestKitchen($state);
        $before = publishTestRow($kitchen);

        $this->actingAs($owner, 'kitchen')->post($path, ['published' => $value])
            ->assertRedirect(route('kitchen.shop'))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === $text && $notice['undo'] === null);

        expect(publishTestRow($kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '出している店' => ['published', '/kitchen/shop/unpublish', '1', 'もう出してあります'],
        '休んでいる店' => ['approved', '/kitchen/shop/publish', '0', 'もう休みにしてあります'],
    ]);

    it('切り替えて送った値（:dataset）は、その形にして「取り消す」を出す', function (string $state, string $path, string $value, string $text, string $undo, string $action): void {
        [$kitchen, $owner] = publishTestKitchen($state);

        $this->actingAs($owner, 'kitchen')->post($path, ['published' => $value])
            ->assertRedirect(route('kitchen.shop'))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === $text && $notice['undo'] === route($undo));

        expect($kitchen->fresh()?->published_at === null)->toBe($value === '0')
            ->and(AuditLog::query()->sole()->action)->toBe($action);
    })->with([
        '出している店が休みに' => ['published', '/kitchen/shop/unpublish', '0', 'お店を休みにしました', 'kitchen.shop.publish', 'kitchen.unpublished'],
        '休んでいる店が出す' => ['approved', '/kitchen/shop/publish', '1', 'お店を出しました', 'kitchen.shop.unpublish', 'kitchen.published'],
    ]);

    it('published が 0・1 でない（:dataset）と 422 で、何も書かない', function (mixed $value): void {
        [$kitchen, $owner] = publishTestKitchen('approved');
        $before = publishTestRow($kitchen);

        foreach (['/kitchen/shop/publish', '/kitchen/shop/unpublish'] as $path) {
            $this->actingAs($owner, 'kitchen')->post($path, ['published' => $value])->assertStatus(422);
        }

        expect(publishTestRow($kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '2' => ['2'],
        '字' => ['yes'],
        '配列' => [['1']],
    ]);

    it(':dataset の店は出すも外すも断り、行も監査も書かない', function (string $state, string $text): void {
        [$kitchen, $owner] = publishTestKitchen($state);
        $before = publishTestRow($kitchen);

        foreach (['/kitchen/shop/publish', '/kitchen/shop/unpublish'] as $path) {
            $this->actingAs($owner, 'kitchen')->post($path)
                ->assertRedirect(route('kitchen.shop'))
                ->assertSessionHas('notice', [
                    'for' => 'shop-publish',
                    'text' => $text,
                    'undo' => null,
                    'tone' => 'alert',
                ]);
        }

        expect(publishTestRow($kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);

        // 切り替えの無い画面にも、断った訳を出す
        $this->actingAs($owner, 'kitchen')->get('/kitchen/shop')
            ->assertStatus(200)
            ->assertSee($text);
    })->with([
        '止められた店' => ['suspended', '止められているので出せません'],
        '止められた店（公開の印は残る）' => ['suspended_published', '止められているので出せません'],
        '始める前の店' => ['draft', 'お店を始めてから出せます'],
    ]);

    it('ほかの店の行は変えない', function (): void {
        [$kitchen, $owner] = publishTestKitchen('approved');
        [$other] = publishTestKitchen('approved', 'ほかの弁当');
        [$otherPublished] = publishTestKitchen('published', 'ほかの公開の弁当');
        $before = [publishTestRow($other), publishTestRow($otherPublished)];

        $this->actingAs($owner, 'kitchen')->post('/kitchen/shop/publish');
        $this->actingAs($owner, 'kitchen')->post('/kitchen/shop/unpublish');

        expect([publishTestRow($other), publishTestRow($otherPublished)])->toBe($before)
            ->and(AuditLog::query()->pluck('target_id')->unique()->values()->all())->toBe([(string) $kitchen->id]);
    });
});

describe('お店の画面の切り替え', function (): void {
    it(':dataset の店には、今の形の逆の口へ送る切り替えを出す', function (string $state, string $action, bool $checked): void {
        [, $owner] = publishTestKitchen($state);

        $response = $this->actingAs($owner, 'kitchen')->get('/kitchen/shop')->assertStatus(200);

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $box = $dom->querySelector('form[action="'.route($action).'"] input[type="checkbox"][name="published"]');

        expect($box?->getAttribute('aria-label'))->toBe('お店を出す')
            ->and($box?->hasAttribute('checked'))->toBe($checked)
            ->and($response->getContent())->not->toContain('href="'.route('kitchen.start').'"');
    })->with([
        '公開している' => ['published', 'kitchen.shop.unpublish', true],
        '始めたが公開していない' => ['approved', 'kitchen.shop.publish', false],
    ]);

    it(':dataset の店には、切り替えを出さない', function (string $state): void {
        [, $owner] = publishTestKitchen($state);

        $this->actingAs($owner, 'kitchen')->get('/kitchen/shop')
            ->assertStatus(200)
            ->assertDontSee('action="'.route('kitchen.shop.publish').'"', false)
            ->assertDontSee('action="'.route('kitchen.shop.unpublish').'"', false)
            ->assertDontSee('name="published"', false);
    })->with(['suspended', 'suspended_published', 'draft']);
});

describe('守り', function (): void {
    it(':dataset は /kitchen/login へ戻し、何も書かない（kitchen の guard だけ）', function (?Operator $operator): void {
        [$kitchen] = publishTestKitchen('approved');
        $before = publishTestRow($kitchen);

        if ($operator !== null) {
            $this->actingAs($operator, 'operator');
        }

        $this->post('/kitchen/shop/publish')->assertRedirect('/kitchen/login');
        $this->post('/kitchen/shop/unpublish')->assertRedirect('/kitchen/login');

        expect(publishTestRow($kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        'ログインしていない' => [null],
        '運営者でログインしている' => [fn (): Operator => Operator::factory()->create()],
    ]);

    it('token の無い POST は 419 で、何も書かない', function (): void {
        [$kitchen, $owner] = publishTestKitchen('published');
        $before = publishTestRow($kitchen);
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        $this->actingAs($owner, 'kitchen')->post('/kitchen/shop/unpublish')->assertStatus(419);
        $this->actingAs($owner, 'kitchen')->post('/kitchen/shop/publish')->assertStatus(419);

        expect(publishTestRow($kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    });
});
