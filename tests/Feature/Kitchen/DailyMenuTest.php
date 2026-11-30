<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
| 日替わりの月表（設計書 §6-2 K-6・D-41）を、オーナーの組の HTTP で確かめる。
| 今は 2026-12-10 12:00（JST）に止める。今月は 2026-12。今日より前（12/1〜12/9）は変えない。
| 店 A のオーナーでログインする。店 B の枠と品名には触れないことも見る。
| テストの中は店の文脈が無いので、行は scope を外して引く。
*/

/**
 * 品名の行を scope を外して引く。
 *
 * @return Builder<DailyMenu>
 */
function dailyTestRows(): Builder
{
    return DailyMenu::query()->withoutGlobalScope(KitchenScope::class);
}

/**
 * 店の日替わりの枠を作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function dailyTestSlot(Kitchen $kitchen, string $name, array $attributes = []): MenuItem
{
    return MenuItem::factory()->daily()->create(['kitchen_id' => $kitchen->id, 'name' => $name] + $attributes);
}

/**
 * 枠のその日の品名を作る。
 */
function dailyTestRow(MenuItem $slot, string $date, string $name): DailyMenu
{
    return DailyMenu::factory()->forItem($slot)->create(['service_date' => $date, 'name' => $name]);
}

/**
 * 枠のその日の品名（無ければ null）。
 */
function dailyTestName(MenuItem $slot, string $date): ?string
{
    return dailyTestRows()->where('menu_item_id', $slot->id)->where('service_date', $date)->first()?->name;
}

function dailyTestDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/**
 * 月表の保存を送る。
 *
 * @param  array<string, array<int, mixed>>  $names
 * @param  array<string, mixed>  $extra
 */
function dailyTestSave(array $names, string $month = '2026-12', array $extra = []): TestResponse
{
    return test()->from(route('kitchen.daily', ['month' => $month]))
        ->put(route('kitchen.daily.update'), ['month' => $month, 'names' => $names] + $extra);
}

beforeEach(function (): void {
    // JST の 2026-12-10 12:00
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:00:00', 'UTC'));

    $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->slotA = dailyTestSlot($this->kitchen, '日替わり A', ['sort_order' => 1]);
    $this->slotB = dailyTestSlot($this->kitchen, '日替わり B', ['sort_order' => 2]);
    $this->actingAs($this->owner, 'kitchen');
});

describe('月表', function (): void {
    it('今月の日を行に、日替わりの枠を列に、品名を中に出す', function (): void {
        dailyTestRow($this->slotA, '2026-12-15', '唐揚げ弁当');
        dailyTestRow($this->slotB, '2026-12-15', '焼き鮭弁当');
        // 日替わりでない品目と、消した枠は列に出ない
        MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => 'のり弁当']);
        dailyTestSlot($this->kitchen, '消した枠')->delete();

        $response = $this->get('/kitchen/daily')->assertStatus(200);
        $dom = dailyTestDom((string) $response->getContent());

        $columns = array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('thead th')));
        expect($columns)->toBe(['日', '日替わり A', '日替わり B'])
            ->and($dom->querySelectorAll('tbody tr')->length)->toBe(31)
            ->and($dom->querySelector('input[name="names[2026-12-15]['.$this->slotA->id.']"]')?->getAttribute('value'))->toBe('唐揚げ弁当')
            ->and($dom->querySelector('input[name="names[2026-12-15]['.$this->slotB->id.']"]')?->getAttribute('value'))->toBe('焼き鮭弁当')
            ->and($dom->querySelector('input[name="names[2026-12-16]['.$this->slotA->id.']"]')?->getAttribute('value'))->toBe('')
            ->and($dom->querySelector('input[name="month"]')?->getAttribute('value'))->toBe('2026-12')
            ->and($dom->querySelector('form[action="'.route('kitchen.daily.update').'"] input[name="_method"]')?->getAttribute('value'))->toBe('PUT');

        $response->assertSee('2026年12月')
            ->assertSee('おんたけ弁当')
            ->assertDontSee('のり弁当')
            ->assertDontSee('消した枠');
    });

    it('今日より前の日は字だけで出し、今日からは入れられる', function (): void {
        dailyTestRow($this->slotA, '2026-12-09', '昨日の弁当');

        $response = $this->get('/kitchen/daily')->assertStatus(200);
        $dom = dailyTestDom((string) $response->getContent());

        expect($dom->querySelector('input[name="names[2026-12-09]['.$this->slotA->id.']"]'))->toBeNull()
            ->and($dom->querySelector('input[name="names[2026-12-01]['.$this->slotA->id.']"]'))->toBeNull()
            ->and($dom->querySelector('input[name="names[2026-12-10]['.$this->slotA->id.']"]'))->not->toBeNull();
        $response->assertSee('昨日の弁当');
    });

    it('今月は前の月への口が無く、次の月への口がある', function (): void {
        $dom = dailyTestDom((string) $this->get('/kitchen/daily')->assertStatus(200)->getContent());

        expect($dom->querySelector('a[href="'.route('kitchen.daily', ['month' => '2027-01']).'"]'))->not->toBeNull()
            ->and($dom->querySelector('a[href="'.route('kitchen.daily', ['month' => '2026-11']).'"]'))->toBeNull();
    });

    it('12 か月先の月は開けて、そこから先への口は無い', function (): void {
        $response = $this->get('/kitchen/daily?month=2027-12')->assertStatus(200);
        $dom = dailyTestDom((string) $response->getContent());

        $response->assertSee('2027年12月');
        expect($dom->querySelector('a[href="'.route('kitchen.daily', ['month' => '2027-11']).'"]'))->not->toBeNull()
            ->and($dom->querySelector('a[href="'.route('kitchen.daily', ['month' => '2028-01']).'"]'))->toBeNull()
            // 先の月は、1 日から入れられる
            ->and($dom->querySelector('input[name="names[2027-12-01]['.$this->slotA->id.']"]'))->not->toBeNull();
    });

    it('2 月は日の数だけ行を出す', function (): void {
        $dom = dailyTestDom((string) $this->get('/kitchen/daily?month=2027-02')->assertStatus(200)->getContent());

        expect($dom->querySelectorAll('tbody tr')->length)->toBe(28);
    });

    it('今月は JST で決める（UTC ではまだ前の月の夜）', function (): void {
        // UTC 2026-11-30 16:00 = JST 2026-12-01 01:00
        $this->travelTo(CarbonImmutable::parse('2026-11-30 16:00:00', 'UTC'));

        $dom = dailyTestDom((string) $this->get('/kitchen/daily')->assertStatus(200)->getContent());

        expect($dom->querySelector('input[name="month"]')?->getAttribute('value'))->toBe('2026-12')
            ->and($dom->querySelector('input[name="names[2026-12-01]['.$this->slotA->id.']"]'))->not->toBeNull();
        $this->get('/kitchen/daily?month=2026-11')->assertStatus(404);
    });

    it('枠が無いときは、メニューで枠を作る口だけを出す', function (): void {
        MenuItem::query()->withoutGlobalScope(KitchenScope::class)->whereKey([$this->slotA->id, $this->slotB->id])->get()->each->delete();

        $response = $this->get('/kitchen/daily')->assertStatus(200);
        $dom = dailyTestDom((string) $response->getContent());

        $response->assertSee('メニューで日替わりの枠を作る');
        expect($dom->querySelector('table'))->toBeNull()
            ->and($dom->querySelector('form[action="'.route('kitchen.daily.update').'"]'))->toBeNull()
            ->and($dom->querySelector('a.btn--fill[href="'.route('kitchen.menu').'"]'))->not->toBeNull();
    });

    it('ほかの店の枠と品名は出ない', function (): void {
        $other = dailyTestSlot($this->otherKitchen, 'よその日替わり');
        dailyTestRow($other, '2026-12-15', 'よその店の弁当');

        $this->get('/kitchen/daily')->assertStatus(200)
            ->assertDontSee('よその日替わり')
            ->assertDontSee('よその店の弁当');
    });

    it('形の違う月と、開けない月は 404', function (string $query): void {
        $this->get('/kitchen/daily?'.$query)->assertStatus(404);
    })->with([
        '13 月' => ['month=2026-13'],
        '0 月' => ['month=2026-00'],
        '1 桁の月' => ['month=2026-1'],
        '日付' => ['month=2026-12-01'],
        '字' => ['month=abc'],
        '配列' => ['month[]=2026-12'],
        '前の月' => ['month=2026-11'],
        '13 か月先' => ['month=2028-01'],
    ]);

    it('ログインしていなければ、ログインへ戻す', function (): void {
        auth('kitchen')->logout();

        $this->get('/kitchen/daily')->assertRedirect('/kitchen/login');
    });

    it('メニューの一覧から日替わりへ行ける', function (): void {
        $dom = dailyTestDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        expect($dom->querySelector('a[href="'.route('kitchen.daily').'"]'))->not->toBeNull();
    });
});

describe('保存', function (): void {
    it('入れた品名を足し・直し、監査を 1 行書いて、月表へ戻す', function (): void {
        dailyTestRow($this->slotA, '2026-12-15', '唐揚げ弁当');

        dailyTestSave([
            '2026-12-15' => [$this->slotA->id => '生姜焼き弁当', $this->slotB->id => '　焼き鮭弁当 '],
            '2026-12-16' => [$this->slotA->id => '朴葉みそ弁当', $this->slotB->id => ''],
        ])->assertRedirect(route('kitchen.daily', ['month' => '2026-12']))
            ->assertSessionHas('notice.text', '保存しました')
            ->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-15'))->toBe('生姜焼き弁当')
            ->and(dailyTestName($this->slotB, '2026-12-15'))->toBe('焼き鮭弁当')
            ->and(dailyTestName($this->slotA, '2026-12-16'))->toBe('朴葉みそ弁当')
            ->and(dailyTestName($this->slotB, '2026-12-16'))->toBeNull()
            ->and(dailyTestRows()->count())->toBe(3)
            ->and(dailyTestRows()->pluck('kitchen_id')->unique()->all())->toBe([$this->kitchen->id]);

        $log = AuditLog::query()->sole();
        expect($log->action)->toBe('daily_menu.saved')
            ->and($log->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($log->actor_id)->toBe($this->owner->id)
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            // 品名は書かない
            ->and($log->metadata)->toBe(['detail' => ['month' => '2026-12', 'changed' => 3]]);

        $dom = dailyTestDom((string) $this->get(route('kitchen.daily', ['month' => '2026-12']))->getContent());
        expect($dom->querySelector('input[name="names[2026-12-15]['.$this->slotA->id.']"]')?->getAttribute('value'))->toBe('生姜焼き弁当');
    });

    it('今日の品名は保存できる', function (): void {
        dailyTestSave(['2026-12-10' => [$this->slotA->id => '今日の弁当']])->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-10'))->toBe('今日の弁当');
    });

    it('先の月にも保存できる', function (): void {
        dailyTestSave(['2027-12-31' => [$this->slotA->id => '大みそかの弁当']], '2027-12')
            ->assertRedirect(route('kitchen.daily', ['month' => '2027-12']));

        expect(dailyTestName($this->slotA, '2027-12-31'))->toBe('大みそかの弁当');
        expect(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['month' => '2027-12', 'changed' => 1]]);
    });

    it('空にした品名は、その日は無しで行を消す', function (?string $blank): void {
        dailyTestRow($this->slotA, '2026-12-15', '唐揚げ弁当');
        dailyTestRow($this->slotB, '2026-12-15', '焼き鮭弁当');

        dailyTestSave(['2026-12-15' => [$this->slotA->id => $blank]])->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-15'))->toBeNull()
            ->and(dailyTestName($this->slotB, '2026-12-15'))->toBe('焼き鮭弁当')
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['month' => '2026-12', 'changed' => 1]]);
    })->with([
        '空' => [''],
        '空白だけ' => ['　 '],
        'null' => [null],
    ]);

    it('送らなかったます目は変えない', function (): void {
        dailyTestRow($this->slotA, '2026-12-15', '唐揚げ弁当');

        dailyTestSave(['2026-12-16' => [$this->slotA->id => '焼き鮭弁当']])->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-15'))->toBe('唐揚げ弁当');
    });

    it('何も変わらなければ、行も監査も書かない', function (): void {
        $row = dailyTestRow($this->slotA, '2026-12-15', '唐揚げ弁当');
        $before = dailyTestRows()->findOrFail($row->id)->updated_at;
        $this->travel(5)->minutes();

        dailyTestSave([
            '2026-12-15' => [$this->slotA->id => '唐揚げ弁当', $this->slotB->id => ''],
        ])->assertRedirect(route('kitchen.daily', ['month' => '2026-12']))
            ->assertSessionHas('notice.text', '変えた所はありません');
        dailyTestSave([])->assertSessionHasNoErrors();

        expect(dailyTestRows()->count())->toBe(1)
            ->and(dailyTestRows()->findOrFail($row->id)->updated_at->equalTo($before))->toBeTrue()
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('今日より前の日は、送られても変えない', function (): void {
        dailyTestRow($this->slotA, '2026-12-09', '昨日の弁当');

        dailyTestSave([
            '2026-12-09' => [$this->slotA->id => '書き換え', $this->slotB->id => '足した弁当'],
            '2026-12-01' => [$this->slotA->id => ''],
        ])->assertRedirect(route('kitchen.daily', ['month' => '2026-12']))
            ->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-09'))->toBe('昨日の弁当')
            ->and(dailyTestName($this->slotB, '2026-12-09'))->toBeNull()
            ->and(dailyTestRows()->count())->toBe(1)
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('今日より前の日を混ぜても、今日からの日だけを書く', function (): void {
        dailyTestSave([
            '2026-12-09' => [$this->slotA->id => '昨日の弁当'],
            '2026-12-11' => [$this->slotA->id => '明日の弁当'],
        ])->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-09'))->toBeNull()
            ->and(dailyTestName($this->slotA, '2026-12-11'))->toBe('明日の弁当')
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['month' => '2026-12', 'changed' => 1]]);
    });

    it('ログインしていなければ、ログインへ戻し、書かない', function (): void {
        auth('kitchen')->logout();

        dailyTestSave(['2026-12-15' => [$this->slotA->id => '唐揚げ弁当']])->assertRedirect('/kitchen/login');

        expect(dailyTestRows()->count())->toBe(0);
    });
});

describe('枠に使えない品目', function (): void {
    it('日替わりでない品目・ほかの店の品目・消した枠・無い id は断り、何も書かない', function (string $case): void {
        $slotId = match ($case) {
            'plain' => MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id])->id,
            'other' => dailyTestSlot($this->otherKitchen, 'よその日替わり')->id,
            'deleted' => tap(dailyTestSlot($this->kitchen, '消した枠'))->delete()->id,
            'missing' => 999999,
        };
        dailyTestRow($this->slotA, '2026-12-15', '唐揚げ弁当');

        dailyTestSave([
            // 正しいます目を混ぜても、全部を書かない
            '2026-12-15' => [$this->slotA->id => '生姜焼き弁当'],
            '2026-12-16' => [$slotId => '入れたい弁当'],
        ])->assertRedirect(route('kitchen.daily', ['month' => '2026-12']))
            ->assertSessionHasErrors(['names' => '日替わりの枠を選び直してください']);

        expect(dailyTestName($this->slotA, '2026-12-15'))->toBe('唐揚げ弁当')
            ->and(dailyTestRows()->count())->toBe(1)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '日替わりでない品目' => ['plain'],
        'ほかの店の日替わりの枠' => ['other'],
        '消した枠' => ['deleted'],
        '無い id' => ['missing'],
    ]);

    it('ほかの店の日替わりの品名は変わらない', function (): void {
        $other = dailyTestSlot($this->otherKitchen, 'よその日替わり');
        dailyTestRow($other, '2026-12-15', 'よその店の弁当');

        dailyTestSave(['2026-12-15' => [$other->id => '']])->assertSessionHasErrors('names');
        dailyTestSave(['2026-12-15' => [$this->slotA->id => '唐揚げ弁当']])->assertSessionHasNoErrors();

        expect(dailyTestName($other, '2026-12-15'))->toBe('よその店の弁当')
            ->and(dailyTestName($this->slotA, '2026-12-15'))->toBe('唐揚げ弁当');
    });
});

describe('入力の断り', function (): void {
    it('品名の決まりに合わなければ、そのます目に文を出して、何も書かない', function (string $name, string $message): void {
        $key = 'names.2026-12-15.'.$this->slotA->id;

        $input = [
            '2026-12-15' => [$this->slotA->id => $name],
            '2026-12-16' => [$this->slotA->id => '焼き鮭弁当'],
        ];

        dailyTestSave($input)->assertRedirect(route('kitchen.daily', ['month' => '2026-12']))
            ->assertSessionHasErrors([$key => $message]);

        expect(dailyTestRows()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);

        // 戻った月表は、入れた字とそのます目の文を出す。
        // assertSessionHasErrors の後はテストの session の errors が読めなくなるので、送り直してから開く
        dailyTestSave($input);
        $response = $this->get(route('kitchen.daily', ['month' => '2026-12']))->assertStatus(200);
        $dom = dailyTestDom((string) $response->getContent());
        $cell = $dom->querySelector('input[name="names[2026-12-15]['.$this->slotA->id.']"]');
        expect($dom->querySelector('input[name="names[2026-12-16]['.$this->slotA->id.']"]')?->getAttribute('value'))->toBe('焼き鮭弁当')
            ->and($cell?->getAttribute('aria-invalid'))->toBe('true')
            ->and(trim((string) $dom->getElementById((string) $cell?->getAttribute('aria-describedby'))?->textContent))->toBe('＊'.$message);
    })->with([
        '51 字' => [str_repeat('あ', 51), '品名は 50 字までにしてください'],
        '改行' => ["唐揚げ\n弁当", '品名に使えない字が入っています'],
        'タブ' => ["唐揚げ\t弁当", '品名に使えない字が入っています'],
        '行の区切り' => ["唐揚げ\u{2028}弁当", '品名に使えない字が入っています'],
        '向きの上書き' => ["唐揚げ\u{202E}弁当", '品名に使えない字が入っています'],
    ]);

    it('品名は 50 字まで入れられる', function (): void {
        dailyTestSave(['2026-12-15' => [$this->slotA->id => str_repeat('あ', 50)]])->assertSessionHasNoErrors();

        expect(dailyTestName($this->slotA, '2026-12-15'))->toBe(str_repeat('あ', 50));
    });

    it('品名が字でなければ断る', function (): void {
        dailyTestSave(['2026-12-15' => [$this->slotA->id => ['唐揚げ弁当']]])
            ->assertSessionHasErrors('names.2026-12-15.'.$this->slotA->id);

        expect(dailyTestRows()->count())->toBe(0);
    });

    it('その月の日でない鍵は断る', function (string $date): void {
        dailyTestSave([$date => [$this->slotA->id => '唐揚げ弁当']])
            ->assertSessionHasErrors(['names' => 'その月の日だけを入れてください']);

        expect(dailyTestRows()->count())->toBe(0);
    })->with([
        '次の月の日' => ['2027-01-01'],
        '無い日' => ['2026-12-32'],
        '形の違う日' => ['2026-12-1'],
        '字' => ['abc'],
    ]);

    it('枠の鍵が正の整数でなければ断る', function (string $slot): void {
        dailyTestSave(['2026-12-15' => [$slot => '唐揚げ弁当']])
            ->assertSessionHasErrors(['names' => '日替わりの枠を選び直してください']);

        expect(dailyTestRows()->count())->toBe(0);
    })->with([
        '字' => ['a'],
        '0' => ['0'],
        '頭に 0' => ['01'],
    ]);

    it('日ごとの品名が配列でなければ断る', function (): void {
        dailyTestSave(['2026-12-15' => '唐揚げ弁当'])->assertSessionHasErrors('names.2026-12-15');

        expect(dailyTestRows()->count())->toBe(0);
    });

    it('形の違う月と開けない月は断り、何も書かない', function (mixed $month): void {
        test()->from(route('kitchen.daily'))
            ->put(route('kitchen.daily.update'), ['month' => $month, 'names' => ['2026-12-15' => [$this->slotA->id => '唐揚げ弁当']]])
            ->assertRedirect(route('kitchen.daily'))
            ->assertSessionHasErrors(['month']);

        expect(dailyTestRows()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '無い' => [null],
        '13 月' => ['2026-13'],
        '字' => ['abc'],
        '配列' => [['2026-12']],
        '前の月' => ['2026-11'],
        '13 か月先' => ['2028-01'],
    ]);

    it('店の id を送っても、文脈の店の枠にしか書かない', function (): void {
        dailyTestSave(['2026-12-15' => [$this->slotA->id => '唐揚げ弁当']], '2026-12', ['kitchen_id' => (string) $this->otherKitchen->id])
            ->assertSessionHasNoErrors();

        expect(dailyTestRows()->sole()->kitchen_id)->toBe($this->kitchen->id);
    });
});

describe('CSRF', function (): void {
    it('token の無い PUT は 419 で、何も書かない', function (): void {
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        $this->put(route('kitchen.daily.update'), ['month' => '2026-12', 'names' => ['2026-12-15' => [$this->slotA->id => '唐揚げ弁当']]])
            ->assertStatus(419);

        expect(dailyTestRows()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
    });
});
