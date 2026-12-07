<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Mail\AlertMail;
use App\Mail\Ops\KitchenStartedNoticeMail;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Operator;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

// お店を始める（設計書 §6-2 K-2・Q-21・§6-1 O-8・§5-3）。

beforeEach(function (): void {
    Mail::fake();
    config([
        'hirutasu.operator_notify_email' => 'notice@hirutasu.example.jp',
        'hirutasu.alert_email' => 'alert@hirutasu.example.jp',
    ]);

    $this->kitchen = startTestReadyKitchen('おんたけ弁当');
    $this->owner = KitchenAccount::factory()->create([
        'kitchen_id' => $this->kitchen->id,
        'email' => 'owner@ontake.example.jp',
        'owner_name' => '木曽 花子',
        'owner_phone' => '090-9876-5432',
    ]);
});

/**
 * そろった DRAFT の店（店名・電話・宛先・品目 1 つ）。
 *
 * @param  array<string, mixed>  $over
 */
function startTestReadyKitchen(string $name, array $over = []): Kitchen
{
    $kitchen = Kitchen::factory()->create([
        'name' => $name,
        'phone' => '0264-12-3456',
        'notify_email' => 'order-'.md5($name).'@ontake.example.jp',
        ...$over,
    ]);
    MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => $name.'の弁当']);

    return $kitchen;
}

/**
 * kitchens の行を、DB の生の値で返す（比べる用）。
 *
 * @return array<string, mixed>
 */
function startTestRow(Kitchen $kitchen): array
{
    return (array) DB::table('kitchens')->where('id', $kitchen->id)->first();
}

/**
 * そろえるものの行（字・リンク・済みか）を画面の順で返す。
 *
 * @return list<array{label: string, href: string, state: string}>
 */
function startTestItems(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $rows = [];

    foreach ($dom->querySelectorAll('[data-readiness-item]') as $row) {
        $rows[] = [
            'label' => trim((string) $row->querySelector('.name')?->textContent),
            'href' => (string) $row->getAttribute('href'),
            'state' => trim((string) $row->querySelector('.state')?->textContent),
        ];
    }

    return $rows;
}

/**
 * 店の状態の列を書く（テストの用意。app の外なので StateWrites::run を呼んでよい）。
 *
 * @param  array<string, mixed>  $state
 */
function startTestSetState(Kitchen $kitchen, array $state): void
{
    StateWrites::run(fn (): bool => $kitchen->forceFill($state)->save());
}

describe('お店を始める画面', function (): void {
    it('そろっていれば、4 つとも済みで、始める form を出す', function (): void {
        $response = $this->actingAs($this->owner, 'kitchen')->get('/kitchen/start')
            ->assertStatus(200)
            ->assertSee('<h1>お店を始める</h1>', false)
            ->assertSee('action="'.route('kitchen.start.store').'"', false);

        expect(startTestItems((string) $response->getContent()))->toBe([
            ['label' => '店の名前', 'href' => route('kitchen.shop'), 'state' => '済み'],
            ['label' => '電話', 'href' => route('kitchen.shop'), 'state' => '済み'],
            ['label' => '発注の知らせの宛先', 'href' => route('kitchen.shop'), 'state' => '済み'],
            ['label' => '弁当 1 品以上', 'href' => route('kitchen.menu'), 'state' => '済み'],
        ]);
    });

    it(':dataset がそろっていないと、その項目を「まだ」にし、押せないボタンを出す', function (Closure $break, string $label): void {
        $break($this->kitchen);

        $response = $this->actingAs($this->owner, 'kitchen')->get('/kitchen/start')
            ->assertStatus(200)
            ->assertDontSee('action="'.route('kitchen.start.store').'"', false)
            ->assertSee('aria-disabled="true"', false)
            ->assertSee('そろうと押せます');

        $missing = array_values(array_filter(startTestItems((string) $response->getContent()), fn (array $row): bool => $row['state'] === 'まだ'));
        expect(array_column($missing, 'label'))->toBe([$label]);
    })->with([
        '店の名前（全角の空白だけ）' => [fn (Kitchen $k) => $k->forceFill(['name' => '　'])->save(), '店の名前'],
        '電話' => [fn (Kitchen $k) => $k->forceFill(['phone' => null])->save(), '電話'],
        '発注の知らせの宛先（形が違う）' => [fn (Kitchen $k) => $k->forceFill(['notify_email' => 'order@'])->save(), '発注の知らせの宛先'],
        '品目（消した品目だけ）' => [fn (Kitchen $k) => MenuItem::query()->withoutGlobalScopes()->where('kitchen_id', $k->id)->sole()->delete(), '弁当 1 品以上'],
    ]);

    it('始めた後の店（:dataset）は、今日の画面へ戻す', function (array $state): void {
        startTestSetState($this->kitchen, $state);

        $this->actingAs($this->owner, 'kitchen')->get('/kitchen/start')
            ->assertRedirect(route('kitchen.home'));
    })->with([
        '始めている' => [['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto]],
        '止められている' => [fn (): array => ['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => CarbonImmutable::now('UTC')]],
    ]);
});

describe('始める', function (): void {
    it('DRAFT から APPROVED にし、公開を立て、監査に 1 行書き、運営者へ知らせを 1 通積む', function (): void {
        $now = CarbonImmutable::parse('2026-12-01 03:04:05.123456', 'UTC');
        $this->travelTo($now);

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')
            ->assertRedirect(route('kitchen.home'))
            ->assertSessionHas('notice', [
                'for' => 'started',
                'text' => 'お店を始めました',
                'undo' => null,
                'tone' => 'ok',
            ]);

        $kitchen = $this->kitchen->fresh();
        expect($kitchen?->status)->toBe(KitchenStatus::Approved)
            ->and($kitchen?->approved_via)->toBe(ApprovedVia::Auto)
            ->and($kitchen?->published_at?->format('Y-m-d H:i:s.u'))->toBe('2026-12-01 03:04:05.123456')
            ->and($kitchen?->suspended_at)->toBeNull();

        $log = AuditLog::query()->sole();
        expect($log->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($log->actor_id)->toBe($this->owner->id)
            ->and($log->action)->toBe('kitchen.started')
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            // JSON の列はキーの並びを保たないので、並びを見ずに比べる
            ->and($log->metadata)->toEqual(['detail' => ['from' => 'DRAFT', 'to' => 'APPROVED']]);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(KitchenStartedNoticeMail::class, function (KitchenStartedNoticeMail $mail): bool {
            $text = $mail->render();

            // 本文は店の名前・日時（JST）・id だけ。オーナーのメール・氏名・電話と、店の宛先・電話を載せない
            foreach (['owner@ontake.example.jp', '木曽 花子', '090-9876-5432', $this->kitchen->notify_email, '0264-12-3456'] as $secret) {
                expect($text)->not->toContain($secret);
            }

            return $mail->hasTo('notice@hirutasu.example.jp')
                && $mail->kitchenName === 'おんたけ弁当'
                && $mail->startedAtJst === '2026-12-01 12:04'
                && $mail->kitchenId === $this->kitchen->id;
        });
    });

    it('始めた後の今日の画面に知らせを出し、「取り消す」と始める帯は出さない', function (): void {
        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start');

        // 前の要求で読み込んだ店（relation）を持ち越さないよう、オーナーを読み直す
        $response = $this->actingAs($this->owner->fresh() ?? $this->owner, 'kitchen')->get('/kitchen')
            ->assertStatus(200)
            ->assertDontSee('取り消す');

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        expect(trim((string) $dom->querySelector('.notice[role="status"] .grow')?->textContent))->toBe('お店を始めました')
            ->and($dom->querySelector('[data-start-band]'))->toBeNull();
    });

    it('押し直しは「もう始めています」で、行も監査もメールも増えない', function (): void {
        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')->assertRedirect(route('kitchen.home'));
        $before = startTestRow($this->kitchen);

        $this->travel(5)->minutes();
        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')
            ->assertRedirect(route('kitchen.home'))
            ->assertSessionHas('notice', [
                'for' => 'started',
                'text' => 'もう始めています',
                'undo' => null,
                'tone' => 'quiet',
            ]);

        expect(startTestRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(1);
        Mail::assertQueuedCount(1);
    });

    it('止められた店が押しても、状態も公開も変えず、知らせを出さずに今日の画面へ戻す', function (): void {
        $suspendedAt = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');
        startTestSetState($this->kitchen, ['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => $suspendedAt]);
        $before = startTestRow($this->kitchen);

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')
            ->assertRedirect(route('kitchen.home'))
            ->assertSessionMissing('notice');

        expect(startTestRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
        Mail::assertNothingQueued();

        // 今日の画面には「お店は止められています」だけを出し、「もう始めています」と食い違わせない
        $this->actingAs($this->owner->fresh() ?? $this->owner, 'kitchen')->get('/kitchen')
            ->assertOk()
            ->assertSee('お店は止められています')
            ->assertDontSee('もう始めています');
    });

    it('そろっていないと始めず、この画面へ戻して訳を出す（行も監査もメールも無い）', function (): void {
        $this->kitchen->forceFill(['phone' => null])->save();
        $before = startTestRow($this->kitchen);

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')
            ->assertRedirect(route('kitchen.start'))
            ->assertSessionHas('notice.text', 'そろっていないので、まだ始められません');

        expect(startTestRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
        Mail::assertNothingQueued();

        $this->actingAs($this->owner, 'kitchen')->get('/kitchen/start')
            ->assertStatus(200)
            ->assertSee('そろっていないので、まだ始められません');
    });

    it('ほかの店の品目は数えない（自分の店に品目が無ければ始められない）', function (): void {
        MenuItem::query()->withoutGlobalScopes()->where('kitchen_id', $this->kitchen->id)->sole()->delete();
        startTestReadyKitchen('ほかの弁当');

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')
            ->assertRedirect(route('kitchen.start'));

        expect($this->kitchen->fresh()?->status)->toBe(KitchenStatus::Draft);
    });

    it('ほかの店の行は変えない', function (): void {
        $other = startTestReadyKitchen('ほかの弁当');
        $before = startTestRow($other);

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')->assertRedirect(route('kitchen.home'));

        expect(startTestRow($other))->toBe($before)
            ->and($this->kitchen->fresh()?->status)->toBe(KitchenStatus::Approved);
        Mail::assertQueued(KitchenStartedNoticeMail::class, fn (KitchenStartedNoticeMail $mail): bool => $mail->kitchenId === $this->kitchen->id);
        Mail::assertQueuedCount(1);
    });

    it('運営者の宛先が無くても始め、知らせの代わりにアラートを積む（店の id だけ）', function (): void {
        config(['hirutasu.operator_notify_email' => null]);

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')->assertRedirect(route('kitchen.home'));

        expect($this->kitchen->fresh()?->status)->toBe(KitchenStatus::Approved);
        Mail::assertNotQueued(KitchenStartedNoticeMail::class);
        Mail::assertQueued(AlertMail::class, function (AlertMail $mail): bool {
            $text = $mail->render();

            return $mail->hasTo('alert@hirutasu.example.jp')
                && str_contains($text, '店の id: '.$this->kitchen->id)
                && ! str_contains($text, 'owner@ontake.example.jp')
                && ! str_contains($text, '090-9876-5432');
        });
    });
});

describe('ホームの案内', function (): void {
    it('はじめの情報が済み、まだ始めていなければ、/kitchen/start への帯を出す', function (): void {
        $response = $this->actingAs($this->owner, 'kitchen')->get('/kitchen')->assertStatus(200);

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        expect($dom->querySelector('[data-start-band] a')?->getAttribute('href'))->toBe(route('kitchen.start'))
            ->and(route('kitchen.start'))->toEndWith('/kitchen/start');
    });

    it('始めた後の店と、はじめの情報がまだの店には、始める帯を出さない', function (): void {
        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start');
        $this->actingAs($this->owner->fresh() ?? $this->owner, 'kitchen')->get('/kitchen')
            ->assertStatus(200)
            ->assertDontSee('data-start-band', false);

        $draft = startTestReadyKitchen('準備中の弁当');
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $draft->id, 'owner_name' => null]);
        $this->actingAs($owner, 'kitchen')->get('/kitchen')
            ->assertStatus(200)
            ->assertSee('data-setup-band', false)
            ->assertDontSee('data-start-band', false);
    });
});

describe('守り', function (): void {
    it(':dataset は /kitchen/login へ戻し、何も書かない（kitchen の guard だけ）', function (?Operator $operator): void {
        $before = startTestRow($this->kitchen);

        if ($operator !== null) {
            $this->actingAs($operator, 'operator');
        }

        $this->get('/kitchen/start')->assertRedirect('/kitchen/login');
        $this->post('/kitchen/start')->assertRedirect('/kitchen/login');

        expect(startTestRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
        Mail::assertNothingQueued();
    })->with([
        'ログインしていない' => [null],
        '運営者でログインしている' => [fn (): Operator => Operator::factory()->create()],
    ]);

    it('token の無い POST は 419 で、何も書かない', function (): void {
        $before = startTestRow($this->kitchen);
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        $this->actingAs($this->owner, 'kitchen')->post('/kitchen/start')->assertStatus(419);

        expect(startTestRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
        Mail::assertNothingQueued();
    });
});
