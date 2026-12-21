<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Operator;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// 運営者が店の情報を直す（admin-design K-20〜K-24・設計書 O-23・D-85）。
// 7 項目の決まりは弁当屋の「お店の情報」と同じ物（ChecksShopProfile）。弁当屋の側は tests/Feature/Kitchen/ShopTest.php。

/**
 * 正しい入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function kitchenEditInput(array $over = []): array
{
    return [
        'name' => '三村商店（本店）',
        'notify_email' => 'order@mimura.example.jp',
        'phone' => '0264-22-3333',
        'prefecture' => '20',
        'address' => '木曽郡木曽町福島 2-2',
        'hours' => '7:00〜13:00',
        'intro' => "木曽の米で作ります。\n毎朝炊きます。",
        'image_quota' => '120',
        ...$over,
    ];
}

/**
 * kitchens の行の、直せる列の値（比べる用・DB の生の値）。
 *
 * @return array<string, mixed>
 */
function kitchenEditRow(Kitchen $kitchen): array
{
    return (array) DB::table('kitchens')
        ->where('id', $kitchen->id)
        ->first(['name', 'notify_email', 'phone', 'prefecture', 'address', 'hours', 'intro', 'image_quota']);
}

/** 公開している店（始めた後なので電話は必須） */
function kitchenEditPublished(): Kitchen
{
    return Kitchen::factory()->create([
        'name' => '三村商店',
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 01:00:00'),
        'notify_email' => 'shop@mimura.example.jp',
        'phone' => '0264-00-0000',
        'prefecture' => 20,
        'address' => '木曽郡木曽町',
        'hours' => '9:00〜14:00',
        'intro' => '手作りの弁当です。',
        'image_quota' => 100,
    ]);
}

/** その店の写真を count 枚作る（品目ごとに 1 枚） */
function kitchenEditImages(Kitchen $kitchen, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        MenuItemImage::factory()->forItem(MenuItem::factory()->create(['kitchen_id' => $kitchen->id]))->create();
    }
}

beforeEach(function (): void {
    $this->operator = Operator::factory()->create();
    $this->kitchen = kitchenEditPublished();
});

describe('直す画面', function (): void {
    it('今の値の入った 1 つの form を出す。見出しは「（店名）の情報を直す」、「やめる」は店の詳細へ', function (): void {
        $response = $this->actingAs($this->operator, 'operator')
            ->get("/ops/kitchens/{$this->kitchen->id}/edit")
            ->assertOk()
            ->assertSee('<h1>三村商店の情報を直す</h1>', false)
            ->assertSee('三村商店へ戻る');

        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $form = $dom->querySelector('form[action="'.route('ops.kitchens.update', $this->kitchen).'"]');
        $value = fn (string $name): ?string => $form?->querySelector('[name="'.$name.'"]')?->getAttribute('value');

        expect($form?->querySelector('input[name="_method"]')?->getAttribute('value'))->toBe('PUT')
            ->and($value('name'))->toBe('三村商店')
            ->and($value('notify_email'))->toBe('shop@mimura.example.jp')
            ->and($value('phone'))->toBe('0264-00-0000')
            ->and($form?->querySelector('select[name="prefecture"] option[selected]')?->getAttribute('value'))->toBe('20')
            ->and($value('address'))->toBe('木曽郡木曽町')
            ->and($value('hours'))->toBe('9:00〜14:00')
            ->and(trim((string) $form?->querySelector('textarea[name="intro"]')?->textContent))->toBe('手作りの弁当です。')
            ->and($value('image_quota'))->toBe('100')
            // 始めた店の電話は必須（「（任意）」を付けない）
            ->and($form?->querySelector('input[name="phone"]')?->hasAttribute('required'))->toBeTrue()
            ->and($form?->querySelector('a')?->getAttribute('href'))->toBe(route('ops.kitchens.show', $this->kitchen))
            ->and(trim((string) $form?->querySelector('a')?->textContent))->toBe('やめる')
            // 締切・営業日・休み・メニューは直さない（K-25）
            ->and($form?->querySelector('[name="cutoff_days_before"], [name="cutoff_minute"], [name="business_weekdays"], [name="closed_days_text"]'))->toBeNull();
    });
});

describe('保存する', function (): void {
    beforeEach(function (): void {
        $this->actingAs($this->operator, 'operator');
    });

    it('同じ kitchens の行に書き、詳細へ戻して「保存しました」を出す。弁当屋の「お店」の画面にも同じ値が出る', function (): void {
        $other = Kitchen::factory()->create(['name' => 'ほかの弁当']);
        $otherBefore = kitchenEditRow($other);

        // 店の id を入力で渡しても、route の店だけを直す
        $this->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput(['kitchen_id' => (string) $other->id, 'id' => (string) $other->id]))
            ->assertRedirect(route('ops.kitchens.show', $this->kitchen))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['for'] === 'kitchen-info' && $notice['text'] === '保存しました' && $notice['tone'] === 'ok');

        expect(kitchenEditRow($this->kitchen))->toBe([
            'name' => '三村商店（本店）',
            'notify_email' => 'order@mimura.example.jp',
            'phone' => '0264-22-3333',
            'prefecture' => 20,
            'address' => '木曽郡木曽町福島 2-2',
            'hours' => '7:00〜13:00',
            'intro' => "木曽の米で作ります。\n毎朝炊きます。",
            'image_quota' => 120,
        ])->and(kitchenEditRow($other))->toBe($otherBefore);

        // 弁当屋の「お店」の画面に、運営者が直した値が出る（データは 1 つ・K-21）
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
        $this->actingAs($owner, 'kitchen')
            ->get('/kitchen/shop')
            ->assertOk()
            ->assertSee('三村商店（本店）')
            ->assertSee('order@mimura.example.jp')
            ->assertSee('0264-22-3333')
            ->assertSee('木曽郡木曽町福島 2-2')
            ->assertSee('7:00〜13:00');
    });

    it('監査に 1 行、だれが・どの店の・どの項目を変えたかだけを書き、値は書かない', function (): void {
        $this->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput([
            'notify_email' => 'shop@mimura.example.jp',
            'prefecture' => '20',
        ]))->assertRedirect();

        $log = AuditLog::query()->sole();
        expect($log->actor_type)->toBe(ActorType::Operator)
            ->and($log->actor_id)->toBe($this->operator->id)
            ->and($log->action)->toBe('kitchen.shop_updated')
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            // 宛先と都道府県は前と同じ値なので入らない。並びは書いた順（弁当屋の側と同じ 7 項目の順・写真の上限は最後）
            ->and($log->metadata)->toBe(['detail' => ['changed' => [
                'name', 'address', 'phone', 'hours', 'intro', 'image_quota',
            ]]]);

        $stored = json_encode(DB::table('audit_logs')->where('id', $log->id)->first(), JSON_UNESCAPED_UNICODE);
        foreach (['三村', '0264', 'mimura', '木曽', '7:00', '120'] as $value) {
            expect($stored)->not->toContain($value);
        }
    });

    it('何も変わらなければ、行も監査も書かない', function (): void {
        $updatedAt = DB::table('kitchens')->where('id', $this->kitchen->id)->value('updated_at');

        $this->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput([
            'name' => ' 三村商店 ',
            'notify_email' => 'shop@mimura.example.jp',
            'phone' => '0264-00-0000',
            'address' => '木曽郡木曽町',
            'hours' => '9:00〜14:00',
            'intro' => '手作りの弁当です。',
            'image_quota' => '100',
        ]))->assertRedirect(route('ops.kitchens.show', $this->kitchen));

        expect(AuditLog::query()->count())->toBe(0)
            ->and(DB::table('kitchens')->where('id', $this->kitchen->id)->value('updated_at'))->toBe($updatedAt);
    });

    it('準備中（DRAFT）の店は、電話を空にして保存できる', function (): void {
        $draft = Kitchen::factory()->create(['phone' => '0264-00-1111']);

        $this->put("/ops/kitchens/{$draft->id}", kitchenEditInput(['phone' => '']))
            ->assertRedirect(route('ops.kitchens.show', $draft))
            ->assertSessionHasNoErrors();

        expect(kitchenEditRow($draft)['phone'])->toBeNull();
    });

    it(':dataset は断り、入力を残して直す画面へ戻す。行も監査も変えない', function (array $over, string $field, string $message): void {
        $before = kitchenEditRow($this->kitchen);

        $this->from("/ops/kitchens/{$this->kitchen->id}/edit")
            ->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput($over))
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}/edit")
            ->assertSessionHasErrors([$field => $message])
            ->assertSessionHasInput('hours', '7:00〜13:00');

        expect(kitchenEditRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '店の名前が空' => [['name' => '　'], 'name', '店の名前を入れてください'],
        '電話の形が違う' => [['phone' => '12345'], 'phone', '電話の番号を、市外局番から入れてください'],
        '始めた店の電話が空' => [['phone' => ''], 'phone', '電話を入れてください'],
        '写真の上限が 501' => [['image_quota' => '501'], 'image_quota', '写真の上限は 0〜500 の整数で入れてください'],
    ]);

    it('写真の上限は、今の写真の数より少なくできない（直す画面へ戻す）。同じ数までは下げられる', function (): void {
        kitchenEditImages($this->kitchen, 3);
        // ほかの店の写真は数えない
        kitchenEditImages(Kitchen::factory()->create(), 4);

        $this->from("/ops/kitchens/{$this->kitchen->id}")
            ->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput(['image_quota' => '2']))
            ->assertRedirect("/ops/kitchens/{$this->kitchen->id}/edit")
            ->assertSessionHasErrors(['image_quota' => '写真の上限は、今の写真の数（3 枚）より少なくできません'])
            ->assertSessionHasInput('name', '三村商店（本店）');

        expect(kitchenEditRow($this->kitchen)['image_quota'])->toBe(100)
            ->and(kitchenEditRow($this->kitchen)['name'])->toBe('三村商店')
            ->and(AuditLog::query()->count())->toBe(0);

        $this->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput(['image_quota' => '３']))
            ->assertSessionHasNoErrors();

        expect(kitchenEditRow($this->kitchen)['image_quota'])->toBe(3);
    });
});

describe('入れる人', function (): void {
    it('ログインしていなければ、見る・保存するのどちらも /ops/login へ戻し、行を変えない', function (): void {
        $before = kitchenEditRow($this->kitchen);

        $this->get("/ops/kitchens/{$this->kitchen->id}/edit")->assertRedirect('/ops/login');
        $this->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput())->assertRedirect('/ops/login');

        expect(kitchenEditRow($this->kitchen))->toBe($before);
    });

    it('弁当屋のログインでは、自分の店でも入れない', function (): void {
        $owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
        $before = kitchenEditRow($this->kitchen);

        $this->actingAs($owner, 'kitchen')->get("/ops/kitchens/{$this->kitchen->id}/edit")->assertRedirect('/ops/login');
        $this->actingAs($owner, 'kitchen')->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput())->assertRedirect('/ops/login');

        expect(kitchenEditRow($this->kitchen))->toBe($before)
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('消した店は、見る・保存するのどちらも 404', function (): void {
        StateWrites::run(fn () => $this->kitchen->delete());

        $this->actingAs($this->operator, 'operator');
        $this->get("/ops/kitchens/{$this->kitchen->id}/edit")->assertNotFound();
        $this->put("/ops/kitchens/{$this->kitchen->id}", kitchenEditInput())->assertNotFound();

        expect(AuditLog::query()->count())->toBe(0);
    });
});
