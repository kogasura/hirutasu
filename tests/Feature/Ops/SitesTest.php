<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Operator;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 現場の一覧・作る・直す・止める／再開（設計書 §13-2・§6-1 O-1・O-1b・O-5）。

/**
 * 正しい入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function sitesInput(array $over = []): array
{
    return [
        'name' => '丸の内の現場',
        'prefecture' => '13',
        'address' => '千代田区丸の内 2-2-2',
        'delivery_note' => '南の門の前に置く',
        'markup' => '150',
        ...$over,
    ];
}

/**
 * 現場の監査の行（書いた順）。
 *
 * @return list<AuditLog>
 */
function sitesAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'site')->orderBy('id')->get()->all();
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
});

describe('一覧', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('現場名・都道府県・加算額・止めているかを出す', function (): void {
        Site::factory()->create(['name' => '大阪の現場', 'prefecture' => 27, 'markup' => 1200]);
        Site::factory()->create(['name' => '札幌の現場', 'prefecture' => 1, 'markup' => 0, 'stopped_at' => now()]);

        $response = $this->get('/ops/sites')->assertOk();

        $response->assertSeeInOrder([
            '大阪の現場', '大阪府', '加算額 <span class="num">1,200</span> 円',
            '札幌の現場', '北海道', '加算額 <span class="num">0</span> 円', '止めています',
        ], false);
        expect(substr_count((string) $response->getContent(), '止めています'))->toBe(1);
    });
});

describe('作る', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('現場を作り、監査を 1 行書いて詳細へ戻す', function (): void {
        $response = $this->post('/ops/sites', sitesInput());

        $site = Site::query()->sole();
        $response->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === '現場を作りました');

        expect($site->name)->toBe('丸の内の現場')
            ->and($site->prefecture)->toBe(13)
            ->and($site->address)->toBe('千代田区丸の内 2-2-2')
            ->and($site->delivery_note)->toBe('南の門の前に置く')
            ->and($site->markup)->toBe(150)
            ->and($site->stopped_at)->toBeNull();

        // metadata は MySQL の JSON の列なので、キーの並びは保たれない。並びを見ない toEqual で比べる
        // 名前・住所・申し送りを書かない（決まった形と丸ごと比べる）
        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.created')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['prefecture' => 13, 'markup' => 150]]);
    });

    it('加算額は上限の 10,000 を受ける', function (string $markup, int $expected): void {
        $this->post('/ops/sites', sitesInput(['markup' => $markup]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(Site::query()->sole()->markup)->toBe($expected);
    })->with([
        ['10000', 10000],
    ]);

    it('入力が違えば断り、行も監査も作らない', function (string $field, mixed $value): void {
        $this->from('/ops/sites/create')
            ->post('/ops/sites', sitesInput([$field => $value]))
            ->assertRedirect('/ops/sites/create')
            ->assertSessionHasErrors($field);

        expect(Site::query()->count())->toBe(0)
            ->and(sitesAudits())->toBe([]);
    })->with([
        '加算額が 10001' => ['markup', '10001'],
        '現場名に向きを変える字（U+202E）' => ['name', "丸の内\u{202E}の現場"],
    ]);
});

describe('詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('中身と、止める操作と、店と QR の場所を出す', function (): void {
        $site = Site::factory()->create(['name' => '福岡の現場', 'prefecture' => 40, 'address' => '博多区 1-1', 'markup' => 300, 'delivery_note' => '詰所に渡す']);

        $this->get('/ops/sites/'.$site->id)
            ->assertOk()
            ->assertSeeInOrder(['福岡の現場', '福岡県', '博多区 1-1', '詰所に渡す', '300', '動いています'])
            ->assertSee('/ops/sites/'.$site->id.'/edit', false)
            ->assertSee('action="'.url('/ops/sites/'.$site->id.'/stop').'"', false)
            ->assertDontSee('/resume', false)
            ->assertSee('割り当てた店と QR');
    });
});

describe('直す', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('直して、変わった列の名前と加算額の前後を監査に書く', function (): void {
        $site = Site::factory()->create(['name' => '前の名前', 'prefecture' => 13, 'address' => '前の住所', 'markup' => 100]);

        $this->put('/ops/sites/'.$site->id, sitesInput(['name' => '後の名前', 'prefecture' => '13', 'address' => '後の住所', 'delivery_note' => '', 'markup' => '200']))
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '保存しました');

        $site->refresh();
        expect($site->name)->toBe('後の名前')
            ->and($site->address)->toBe('後の住所')
            ->and($site->delivery_note)->toBeNull()
            ->and($site->markup)->toBe(200);

        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.updated')
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['changed' => ['name', 'address', 'markup'], 'markupFrom' => 100, 'markupTo' => 200]]);
    });
});

describe('止める・再開', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('止めると stopped_at を立て、監査を 1 行書く。押し直しても重ねない。ほかの現場は変えない', function (): void {
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        $this->travelTo('2026-12-10 03:04:05');

        $this->post('/ops/sites/'.$site->id.'/stop')
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'site' && $notice['text'] === '現場を止めました');

        expect($site->refresh()->stopped_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $this->travelTo('2026-12-10 05:00:00');
        $this->post('/ops/sites/'.$site->id.'/stop')->assertRedirect();

        expect($site->refresh()->stopped_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-10 03:04:05');

        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.stopped')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($audits[0]->metadata)->toBeNull()
            ->and($other->refresh()->stopped_at)->toBeNull();
    });

    it('再開すると stopped_at を外し、監査を 1 行書く。押し直しても重ねない。ほかの現場は変えない', function (): void {
        $site = Site::factory()->create(['stopped_at' => now()]);
        $other = Site::factory()->create(['stopped_at' => now()]);

        $this->post('/ops/sites/'.$site->id.'/resume')
            ->assertRedirect('/ops/sites/'.$site->id)
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '現場を再開しました');

        expect($site->refresh()->stopped_at)->toBeNull();

        $this->post('/ops/sites/'.$site->id.'/resume')->assertRedirect();

        $audits = sitesAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('site.resumed')
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $site->id)
            ->and($other->refresh()->stopped_at)->not->toBeNull();
    });
});
