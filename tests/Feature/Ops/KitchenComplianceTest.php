<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// 店の取り決め・営業許可・保険の記録と、写真の枠（設計書 §6-1 O-21・D-39・Q-25）。

/**
 * 正しい入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function complianceInput(array $over = []): array
{
    return [
        'agreement_version' => '2026-12',
        'agreement_signed_at' => '2026-12-01',
        'permit_no' => '長野第 123 号',
        'permit_expires_on' => '2031-03-31',
        'insurance_confirmed_at' => '2026-12-02',
        ...$over,
    ];
}

/**
 * 店の 5 列の今の値（日付は 'Y-m-d'）。
 *
 * @return array<string, string|null>
 */
function complianceColumns(Kitchen $kitchen): array
{
    $kitchen->refresh();

    return [
        'agreement_version' => $kitchen->agreement_version,
        'agreement_signed_at' => $kitchen->agreement_signed_at?->format('Y-m-d'),
        'permit_no' => $kitchen->permit_no,
        'permit_expires_on' => $kitchen->permit_expires_on?->format('Y-m-d'),
        'insurance_confirmed_at' => $kitchen->insurance_confirmed_at?->format('Y-m-d'),
    ];
}

/**
 * 店の監査の行（書いた順）。
 *
 * @return list<AuditLog>
 */
function complianceAudits(): array
{
    /** @var list<AuditLog> */
    return AuditLog::query()->where('target_type', 'kitchen')->orderBy('id')->get()->all();
}

/** その店の写真を count 枚作る（品目ごとに 1 枚） */
function complianceImages(Kitchen $kitchen, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $item = MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
        MenuItemImage::factory()->forItem($item)->create();
    }
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    // JST の 2026-12-10 12:00
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
});

describe('直す画面', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('今の値と、この店の写真の数を出す', function (): void {
        $kitchen = Kitchen::factory()->create([
            'agreement_version' => '第 2 版',
            'agreement_signed_at' => '2026-11-20',
            'permit_no' => '木曽第 9 号',
            'permit_expires_on' => '2030-01-31',
            'insurance_confirmed_at' => '2026-11-21',
            'image_quota' => 60,
        ]);
        complianceImages($kitchen, 2);
        // ほかの店の写真は数えない
        complianceImages(Kitchen::factory()->create(), 3);

        $this->get("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertOk()
            ->assertSee('value="第 2 版"', false)
            ->assertSee('value="2026-11-20"', false)
            ->assertSee('value="木曽第 9 号"', false)
            ->assertSee('value="2030-01-31"', false)
            ->assertSee('value="2026-11-21"', false)
            ->assertSee('value="60"', false)
            ->assertSee('max="2026-12-10"', false)
            ->assertSeeInOrder(['使っている写真', '2', '枚'])
            ->assertSee('action="'.route('ops.kitchens.compliance.update', $kitchen).'"', false)
            ->assertSee('action="'.route('ops.kitchens.image_quota.update', $kitchen).'"', false)
            ->assertSee('name="_method" value="PUT"', false);

        expect(AuditLog::query()->count())->toBe(0);
    });
});

describe('記録を保存する', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('5 列を書き、変えた欄の名前だけを監査に書く', function (): void {
        $kitchen = Kitchen::factory()->create();
        $other = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['permit_no' => '  長野第 123 号　']))
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-compliance' && $notice['text'] === '保存しました' && $notice['tone'] === 'ok');

        expect(complianceColumns($kitchen))->toBe([
            'agreement_version' => '2026-12',
            'agreement_signed_at' => '2026-12-01',
            'permit_no' => '長野第 123 号',
            'permit_expires_on' => '2031-03-31',
            'insurance_confirmed_at' => '2026-12-02',
        ])->and(complianceColumns($other))->toBe(array_fill_keys(array_keys(complianceInput()), null));

        // DATE の列に JST の日付のまま入る（UTC に直してずらさない）
        expect(DB::table('kitchens')->where('id', $kitchen->id)->value('agreement_signed_at'))->toBe('2026-12-01');

        $audits = complianceAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('kitchen.compliance_updated')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $kitchen->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['changed' => [
                'agreement_version', 'agreement_signed_at', 'permit_no', 'permit_expires_on', 'insurance_confirmed_at',
            ]]]);

        // 値は監査に書かない
        expect(json_encode($audits[0]->metadata, JSON_UNESCAPED_UNICODE))->not->toContain('長野第')->not->toContain('2031');
    });

    it(':dataset は断り、行も監査も書かない', function (array $over, string $field, string $message): void {
        $kitchen = Kitchen::factory()->create();

        $this->from("/ops/kitchens/{$kitchen->id}/compliance")
            ->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput($over))
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHasErrors([$field => $message]);

        expect(complianceColumns($kitchen))->toBe(array_fill_keys(array_keys(complianceInput()), null))
            ->and(complianceAudits())->toBe([]);
    })->with([
        '版に向きを変える字' => [['agreement_version' => "2026\u{202E}12"], 'agreement_version', '取り決めの版に使えない字が入っています'],
        '期限が結んだ日より前' => [['permit_expires_on' => '2026-11-30'], 'permit_expires_on', '営業許可の期限は、取り決めを結んだ日より後にしてください'],
    ]);

    it('結んだ日と保険の日は、今日（JST）なら通す', function (): void {
        // UTC の 2026-12-10 15:30 は JST の 2026-12-11 00:30
        $this->travelTo(CarbonImmutable::parse('2026-12-10 15:30:00', 'UTC'));
        $kitchen = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['agreement_signed_at' => '2026-12-11', 'insurance_confirmed_at' => '2026-12-11']))
            ->assertSessionHasNoErrors();

        expect(complianceColumns($kitchen))->toMatchArray(['agreement_signed_at' => '2026-12-11', 'insurance_confirmed_at' => '2026-12-11']);
    });

    it('店の id を入力で送っても、route の店だけを書く', function (): void {
        $kitchen = Kitchen::factory()->create();
        $other = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['kitchen_id' => $other->id, 'id' => $other->id]))
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance");

        expect(complianceColumns($kitchen)['permit_no'])->toBe('長野第 123 号')
            ->and(complianceColumns($other)['permit_no'])->toBeNull();
    });
});

describe('写真の枠', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('枠を変え、前と後の数を監査に書く', function (): void {
        $kitchen = Kitchen::factory()->create();
        $other = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '120'])
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-image-quota' && $notice['text'] === '写真の枠を 120 枚にしました' && $notice['tone'] === 'ok');

        expect($kitchen->refresh()->image_quota)->toBe(120)
            ->and($other->refresh()->image_quota)->toBe(50);

        $audits = complianceAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->action)->toBe('kitchen.image_quota_changed')
            ->and($audits[0]->actor_type)->toBe(ActorType::Operator)
            ->and($audits[0]->actor_id)->toBe($this->operator->id)
            ->and($audits[0]->target_id)->toBe((string) $kitchen->id)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['from' => 50, 'to' => 120]]);
    });

    it(':dataset は枠として通す', function (string $input, int $expected): void {
        $kitchen = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => $input])
            ->assertSessionHasNoErrors();

        expect($kitchen->refresh()->image_quota)->toBe($expected);
    })->with([
        '上限の 500' => ['500', 500],
    ]);

    it('今の写真の数より下げられず、行も監査も書かない', function (): void {
        $kitchen = Kitchen::factory()->create(['image_quota' => 50]);
        complianceImages($kitchen, 3);

        $this->from("/ops/kitchens/{$kitchen->id}/compliance")
            ->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '2'])
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHasErrors(['image_quota' => '写真の枠は、今の写真の数（3 枚）より少なくできません']);

        expect($kitchen->refresh()->image_quota)->toBe(50)
            ->and(complianceAudits())->toBe([]);
    });

    it('ほかの店の写真は数に入れない', function (): void {
        $kitchen = Kitchen::factory()->create(['image_quota' => 50]);
        complianceImages($kitchen, 1);
        complianceImages(Kitchen::factory()->create(), 4);

        $this->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '1'])
            ->assertSessionHasNoErrors();

        expect($kitchen->refresh()->image_quota)->toBe(1);
    });

    it(':dataset は断り、行も監査も書かない', function (mixed $input, string $message): void {
        $kitchen = Kitchen::factory()->create();

        $this->from("/ops/kitchens/{$kitchen->id}/compliance")
            ->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => $input])
            ->assertSessionHasErrors(['image_quota' => $message]);

        expect($kitchen->refresh()->image_quota)->toBe(50)
            ->and(complianceAudits())->toBe([]);
    })->with([
        '501' => ['501', '写真の枠は 0〜500 の整数で入れてください'],
    ]);
});
