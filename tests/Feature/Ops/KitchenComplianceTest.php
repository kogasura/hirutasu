<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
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
    foreach (range(1, $count) as $i) {
        $item = MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
        MenuItemImage::factory()->forItem($item)->create();
    }
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    // JST の 2026-12-10 12:00
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));
});

describe('店の詳細', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('5 列の今の値と写真の枠を出し、直す画面へのリンクを出す', function (): void {
        $kitchen = Kitchen::factory()->create([
            'agreement_version' => '2026-12',
            'agreement_signed_at' => '2026-12-01',
            'permit_no' => '長野第 123 号',
            'permit_expires_on' => '2031-03-31',
            'insurance_confirmed_at' => null,
            'image_quota' => 80,
        ]);

        $this->get("/ops/kitchens/{$kitchen->id}")
            ->assertOk()
            ->assertSeeInOrder([
                '記録と写真の枠',
                '取り決めの版', '2026-12',
                '取り決めを結んだ日', '2026-12-01',
                '営業許可の番号', '長野第 123 号',
                '営業許可の期限', '2031-03-31',
                '保険を確かめた日', 'なし',
                '写真の枠', '80', '枚',
            ])
            ->assertSee('href="'.route('ops.kitchens.compliance.edit', $kitchen).'"', false);
    });

    it('連絡先を見た後の画面にも出す', function (): void {
        $kitchen = Kitchen::factory()->create(['permit_no' => '長野第 456 号']);

        $this->post("/ops/kitchens/{$kitchen->id}/owner-contact")
            ->assertOk()
            ->assertSee('長野第 456 号');
    });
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

    it('変えた欄だけを監査に書き、空にした欄は消す', function (): void {
        $kitchen = Kitchen::factory()->create([
            'agreement_version' => '2026-12',
            'agreement_signed_at' => '2026-12-01',
            'permit_no' => '長野第 123 号',
            'permit_expires_on' => '2031-03-31',
            'insurance_confirmed_at' => '2026-12-02',
        ]);

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['permit_no' => '長野第 777 号', 'insurance_confirmed_at' => '']))
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance");

        expect(complianceColumns($kitchen))->toMatchArray(['permit_no' => '長野第 777 号', 'insurance_confirmed_at' => null, 'agreement_version' => '2026-12']);

        $audits = complianceAudits();
        expect($audits)->toHaveCount(1)
            ->and($audits[0]->metadata)->toEqual(['detail' => ['changed' => ['permit_no', 'insurance_confirmed_at']]]);
    });

    it('全部空でも保存できる（入力はいつも任意）', function (): void {
        config(['hirutasu.launched' => true]);
        $kitchen = Kitchen::factory()->create(['permit_no' => '長野第 123 号']);

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", array_fill_keys(array_keys(complianceInput()), ''))
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHasNoErrors();

        expect(complianceColumns($kitchen))->toBe(array_fill_keys(array_keys(complianceInput()), null))
            ->and(complianceAudits())->toHaveCount(1);
    });

    it('何も変わらなければ行も監査も書かず、「もう保存してあります」と出す', function (): void {
        $kitchen = Kitchen::factory()->create([
            'agreement_version' => '2026-12',
            'agreement_signed_at' => '2026-12-01',
            'permit_no' => '長野第 123 号',
            'permit_expires_on' => '2031-03-31',
            'insurance_confirmed_at' => '2026-12-02',
        ]);
        $updatedAt = $kitchen->refresh()->updated_at;
        $this->travel(5)->minutes();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput())
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-compliance' && $notice['text'] === 'もう保存してあります' && $notice['tone'] === 'quiet');

        expect($kitchen->refresh()->updated_at->equalTo($updatedAt))->toBeTrue()
            ->and(complianceAudits())->toBe([]);
    });

    it('保存した後の画面に知らせを出す', function (): void {
        $kitchen = Kitchen::factory()->create();

        $this->followingRedirects()
            ->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput())
            ->assertOk()
            ->assertSee('保存しました');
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
        '版が 21 字' => [['agreement_version' => str_repeat('版', 21)], 'agreement_version', '取り決めの版は 20 字までにしてください'],
        '版に改行' => [['agreement_version' => "2026\n12"], 'agreement_version', '取り決めの版に使えない字が入っています'],
        '版に向きを変える字' => [['agreement_version' => "2026\u{202E}12"], 'agreement_version', '取り決めの版に使えない字が入っています'],
        '版が壊れた UTF-8' => [['agreement_version' => "2026\xC3\x28"], 'agreement_version', '取り決めの版に使えない字が入っています'],
        '版が配列' => [['agreement_version' => ['2026']], 'agreement_version', '取り決めの版を入れ直してください'],
        '番号が 51 字' => [['permit_no' => str_repeat('1', 51)], 'permit_no', '営業許可の番号は 50 字までにしてください'],
        '番号に段の区切り' => [['permit_no' => "長野\u{2029}123"], 'permit_no', '営業許可の番号に使えない字が入っています'],
        '番号が壊れた UTF-8' => [['permit_no' => "\xFF"], 'permit_no', '営業許可の番号に使えない字が入っています'],
        '結んだ日が日付でない' => [['agreement_signed_at' => '2026/12/01'], 'agreement_signed_at', '取り決めを結んだ日を日付で入れてください'],
        '結んだ日が無い日' => [['agreement_signed_at' => '2026-02-30'], 'agreement_signed_at', '取り決めを結んだ日を日付で入れてください'],
        '結んだ日が明日（JST）' => [['agreement_signed_at' => '2026-12-11'], 'agreement_signed_at', '取り決めを結んだ日は今日より後にできません'],
        '結んだ日が 2000 年より前' => [['agreement_signed_at' => '1999-12-31', 'permit_expires_on' => '2031-03-31'], 'agreement_signed_at', '取り決めを結んだ日は 2000-01-01 より前にできません'],
        '期限が結んだ日と同じ' => [['permit_expires_on' => '2026-12-01'], 'permit_expires_on', '営業許可の期限は、取り決めを結んだ日より後にしてください'],
        '期限が結んだ日より前' => [['permit_expires_on' => '2026-11-30'], 'permit_expires_on', '営業許可の期限は、取り決めを結んだ日より後にしてください'],
        '期限が 2099 年より後' => [['permit_expires_on' => '2100-01-01'], 'permit_expires_on', '営業許可の期限は 2099-12-31 より後にできません'],
        '期限が日付でない' => [['permit_expires_on' => 'あした'], 'permit_expires_on', '営業許可の期限を日付で入れてください'],
        '保険の日が明日（JST）' => [['insurance_confirmed_at' => '2026-12-11'], 'insurance_confirmed_at', '保険を確かめた日は今日より後にできません'],
        '保険の日が日付でない' => [['insurance_confirmed_at' => '12-02'], 'insurance_confirmed_at', '保険を確かめた日を日付で入れてください'],
    ]);

    it('結んだ日と保険の日は、今日（JST）なら通す', function (): void {
        // UTC の 2026-12-10 15:30 は JST の 2026-12-11 00:30
        $this->travelTo(CarbonImmutable::parse('2026-12-10 15:30:00', 'UTC'));
        $kitchen = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['agreement_signed_at' => '2026-12-11', 'insurance_confirmed_at' => '2026-12-11']))
            ->assertSessionHasNoErrors();

        expect(complianceColumns($kitchen))->toMatchArray(['agreement_signed_at' => '2026-12-11', 'insurance_confirmed_at' => '2026-12-11']);
    });

    it('結んだ日が空なら、期限は過ぎた日でも記録できる', function (): void {
        $kitchen = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['agreement_signed_at' => '', 'permit_expires_on' => '2020-01-31']))
            ->assertSessionHasNoErrors();

        expect(complianceColumns($kitchen))->toMatchArray(['agreement_signed_at' => null, 'permit_expires_on' => '2020-01-31']);
    });

    it('店の id を入力で送っても、route の店だけを書く', function (): void {
        $kitchen = Kitchen::factory()->create();
        $other = Kitchen::factory()->create();

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput(['kitchen_id' => $other->id, 'id' => $other->id]))
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance");

        expect(complianceColumns($kitchen)['permit_no'])->toBe('長野第 123 号')
            ->and(complianceColumns($other)['permit_no'])->toBeNull();
    });

    it('監査が書けないときは行も戻す', function (): void {
        config(['app.debug' => false]);
        $kitchen = Kitchen::factory()->create();
        AuditLog::creating(static function (): never {
            throw new RuntimeException('監査を書けません。');
        });

        $this->put("/ops/kitchens/{$kitchen->id}/compliance", complianceInput())->assertStatus(500);

        expect(complianceColumns($kitchen)['permit_no'])->toBeNull();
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
        '写真が無ければ 0' => ['0', 0],
        '上限の 500' => ['500', 500],
        '全角の数字と前後の空白' => ['　１２０ ', 120],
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

    it('消した品目の写真は数に入れない（写真を足す側と同じ数え方）。止めた写真は数える', function (): void {
        $kitchen = Kitchen::factory()->create(['image_quota' => 50]);
        complianceImages($kitchen, 1);
        // 運営が止めた写真は、品目を消しても行が残る（Q-25）。消した品目の分は数えない
        $deleted = MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
        MenuItemImage::factory()->forItem($deleted)->create(['disabled_at' => CarbonImmutable::now()]);
        $deleted->delete();
        // 止めた写真でも、品目が残っていれば数える
        $disabled = MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);
        MenuItemImage::factory()->forItem($disabled)->create(['disabled_at' => CarbonImmutable::now()]);

        $this->get("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertOk()
            ->assertSeeInOrder(['使っている写真', '2', '枚']);

        $this->from("/ops/kitchens/{$kitchen->id}/compliance")
            ->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '1'])
            ->assertSessionHasErrors(['image_quota' => '写真の枠は、今の写真の数（2 枚）より少なくできません']);

        $this->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '2'])
            ->assertSessionHasNoErrors();

        expect($kitchen->refresh()->image_quota)->toBe(2);
    });

    it('ほかの店の写真は数に入れない', function (): void {
        $kitchen = Kitchen::factory()->create(['image_quota' => 50]);
        complianceImages($kitchen, 1);
        complianceImages(Kitchen::factory()->create(), 4);

        $this->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '1'])
            ->assertSessionHasNoErrors();

        expect($kitchen->refresh()->image_quota)->toBe(1);
    });

    it('同じ数なら行も監査も書かず、「もう N 枚にしてあります」と出す', function (): void {
        $kitchen = Kitchen::factory()->create(['image_quota' => 80]);

        $this->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '80'])
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance")
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-image-quota' && $notice['text'] === 'もう 80 枚にしてあります' && $notice['tone'] === 'quiet');

        expect(complianceAudits())->toBe([]);
    });

    it('変えた後の画面に知らせと新しい枠を出す', function (): void {
        $kitchen = Kitchen::factory()->create();

        $this->followingRedirects()
            ->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => '70'])
            ->assertOk()
            ->assertSee('写真の枠を 70 枚にしました')
            ->assertSee('value="70"', false);
    });

    it(':dataset は断り、行も監査も書かない', function (mixed $input, string $message): void {
        $kitchen = Kitchen::factory()->create();

        $this->from("/ops/kitchens/{$kitchen->id}/compliance")
            ->put("/ops/kitchens/{$kitchen->id}/image-quota", ['image_quota' => $input])
            ->assertSessionHasErrors(['image_quota' => $message]);

        expect($kitchen->refresh()->image_quota)->toBe(50)
            ->and(complianceAudits())->toBe([]);
    })->with([
        '空' => ['', '写真の枠を入れてください'],
        '501' => ['501', '写真の枠は 0〜500 の整数で入れてください'],
        '負の数' => ['-1', '写真の枠は 0〜500 の整数で入れてください'],
        '小数' => ['10.5', '写真の枠は 0〜500 の整数で入れてください'],
        '字' => ['たくさん', '写真の枠は 0〜500 の整数で入れてください'],
        '壊れた UTF-8' => ["\xFF", '写真の枠は 0〜500 の整数で入れてください'],
        '配列' => [['10'], '写真の枠は 0〜500 の整数で入れてください'],
    ]);
});

dataset('ops compliance routes', [
    ['GET', '/ops/kitchens/{id}/compliance'],
    ['PUT', '/ops/kitchens/{id}/compliance'],
    ['PUT', '/ops/kitchens/{id}/image-quota'],
]);

describe('無い店', function (): void {
    it('無い店・消した店・数字でない id は 404 で、監査を書かない', function (string $method, string $uri): void {
        $this->actingAs($this->operator, 'operator');
        $deleted = Kitchen::factory()->create(['deleted_at' => CarbonImmutable::parse('2026-11-20 00:00:00')]);
        $missing = (int) Kitchen::withTrashed()->max('id') + 1;
        $input = [...complianceInput(), 'image_quota' => '60'];

        $this->call($method, str_replace('{id}', (string) $missing, $uri), $input)->assertNotFound();
        $this->call($method, str_replace('{id}', (string) $deleted->id, $uri), $input)->assertNotFound();
        $this->call($method, str_replace('{id}', $deleted->id.'abc', $uri), $input)->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    })->with('ops compliance routes');
});

describe('入れない人', function (): void {
    it(':dataset は /ops/login へ戻し、何も変えない', function (Closure $login, string $method, string $uri): void {
        $kitchen = Kitchen::factory()->create();
        $owner = $login($kitchen);

        if ($owner instanceof KitchenAccount) {
            $this->actingAs($owner, 'kitchen');
        }

        $this->call($method, str_replace('{id}', (string) $kitchen->id, $uri), [...complianceInput(), 'image_quota' => '99'])
            ->assertRedirect('/ops/login');

        expect(complianceColumns($kitchen)['permit_no'])->toBeNull()
            ->and($kitchen->refresh()->image_quota)->toBe(50)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        'ログインなし' => [fn (): Closure => fn (Kitchen $kitchen): ?KitchenAccount => null],
        'オーナーのログイン' => [fn (): Closure => fn (Kitchen $kitchen): KitchenAccount => KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id])],
    ])->with('ops compliance routes');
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

    it('token の無い送信は 419 で断り、何も変えない', function (string $uri): void {
        $kitchen = Kitchen::factory()->create();

        $this->put(str_replace('{id}', (string) $kitchen->id, $uri), [...complianceInput(), 'image_quota' => '99'])
            ->assertStatus(419);

        expect(complianceColumns($kitchen)['permit_no'])->toBeNull()
            ->and($kitchen->refresh()->image_quota)->toBe(50)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '/ops/kitchens/{id}/compliance',
        '/ops/kitchens/{id}/image-quota',
    ]);

    it('token が合えば通る', function (): void {
        $kitchen = Kitchen::factory()->create();

        $this->withSession(['_token' => 'test-token'])
            ->put("/ops/kitchens/{$kitchen->id}/image-quota", ['_token' => 'test-token', 'image_quota' => '99'])
            ->assertRedirect("/ops/kitchens/{$kitchen->id}/compliance");

        expect($kitchen->refresh()->image_quota)->toBe(99);
    });
});
