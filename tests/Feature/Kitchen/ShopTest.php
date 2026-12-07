<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// お店（設計書 §13-2・§6-2 K-3）。お店の情報の form（いまのお店と運営の連絡先は D-62、営業する曜日と定休日は D-63 で外した）。
// 上のカレンダーは ShopCalendarTest、毎週の休みは ShopWeekdaysTest で見る。

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'notify_email' => 'order@ontake.example.jp',
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
});

/**
 * 正しい入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function shopTestInput(array $over = []): array
{
    return [
        'name' => 'おんたけ弁当',
        'notify_email' => 'order@ontake.example.jp',
        'prefecture' => '20',
        'address' => '木曽郡木曽町福島 1-2',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜14:00',
        'intro' => "木曽のお米で作ります。\n毎朝炊きます。",
        ...$over,
    ];
}

/**
 * kitchens の行を、DB の生の値で返す（比べる用）。
 *
 * @return array<string, mixed>
 */
function shopTestRow(Kitchen $kitchen): array
{
    return (array) DB::table('kitchens')->where('id', $kitchen->id)->first();
}

/**
 * お店を始めた後の店の列（公開している／始めたが公開していない／止められている）。
 *
 * @return array<string, mixed>
 */
function shopTestStarted(string $state): array
{
    $now = CarbonImmutable::now('UTC');

    return match ($state) {
        'published' => ['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => $now],
        'approved' => ['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto],
        'suspended' => ['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => $now],
    };
}

it('お店の情報の画面（編集する）に、今の値の入った form を出す', function (): void {
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽郡木曽町福島 1-2',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜14:00',
        'intro' => '木曽のお米で作ります',
    ])->save();

    $response = $this->actingAs($this->owner, 'kitchen')->get('/kitchen/shop/edit')
        ->assertStatus(200)
        ->assertSee('<h1>お店の情報</h1>', false)
        ->assertSee('action="'.route('kitchen.shop.update').'"', false)
        ->assertSee('name="_method" value="PUT"', false)
        ->assertSee('value="おんたけ弁当"', false)
        ->assertSee('value="order@ontake.example.jp"', false)
        ->assertSee('value="0264-12-3456"', false)
        ->assertSee('<option value="20" selected>長野県</option>', false)
        ->assertSee('value="木曽郡木曽町福島 1-2"', false)
        ->assertSee('value="6:00〜14:00"', false)
        ->assertSee('>木曽のお米で作ります</textarea>', false);

    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    // 紹介文の欄は高さを固定する印のクラス（D-62・CSS の .input--intro）
    expect($dom->getElementById('f-intro')?->getAttribute('class'))->toContain('input--intro');
});

it('保存すると、店の行に書いてお店の画面へ戻し、監査に変えた欄の名前だけを 1 行書く', function (): void {
    $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/shop/edit')
        ->put('/kitchen/shop', shopTestInput(['name' => 'おんたけ弁当（本店）']))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    $kitchen = Kitchen::query()->findOrFail($this->kitchen->id);
    expect($kitchen->name)->toBe('おんたけ弁当（本店）')
        ->and($kitchen->notify_email)->toBe('order@ontake.example.jp')
        ->and($kitchen->prefecture)->toBe(20)
        ->and($kitchen->address)->toBe('木曽郡木曽町福島 1-2')
        ->and($kitchen->phone)->toBe('0264-12-3456')
        ->and($kitchen->hours)->toBe('6:00〜14:00')
        ->and($kitchen->intro)->toBe("木曽のお米で作ります。\n毎朝炊きます。");

    $log = AuditLog::query()->sole();
    expect($log->actor_type)->toBe(ActorType::KitchenOwner)
        ->and($log->actor_id)->toBe($this->owner->id)
        ->and($log->action)->toBe('kitchen.shop_updated')
        ->and($log->target_type)->toBe('kitchen')
        ->and($log->target_id)->toBe((string) $this->kitchen->id)
        // notify_email は前と同じ値なので入らない。並びは書いた順
        ->and($log->metadata)->toBe(['detail' => ['changed' => [
            'name', 'prefecture', 'address', 'phone', 'hours', 'intro',
        ]]]);

    // 値は監査に残さない
    $stored = json_encode(DB::table('audit_logs')->where('id', $log->id)->first(), JSON_UNESCAPED_UNICODE);
    foreach (['おんたけ', '0264-12-3456', 'order@ontake.example.jp', '木曽'] as $value) {
        expect($stored)->not->toContain($value);
    }
});

it('お店を始めた後の店は、電話を空にすると断り、行を変えない', function (string $state, array $over, bool $drop): void {
    $kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'notify_email' => 'order@ontake.example.jp',
        'phone' => '0264-12-3456',
        ...shopTestStarted($state),
    ]);
    $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);
    $before = shopTestRow($kitchen);

    $input = shopTestInput(['name' => 'おんたけ弁当（本店）', ...$over]);
    if ($drop) {
        unset($input['phone']);
    }

    $this->actingAs($owner, 'kitchen')
        ->from('/kitchen/shop/edit')
        ->put('/kitchen/shop', $input)
        ->assertRedirect('/kitchen/shop/edit')
        ->assertSessionHasErrors(['phone' => '電話を入れてください']);

    expect(shopTestRow($kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '公開している' => ['published'],
])->with([
    '空' => [['phone' => ''], false],
]);

it('準備中（DRAFT）の店は、電話を空にできる', function (array $over, bool $drop): void {
    // 電話のほかは入力と同じ値にしておき、変わるのが電話だけになるようにする
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽郡木曽町福島 1-2',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜14:00',
        'intro' => "木曽のお米で作ります。\n毎朝炊きます。",
    ])->save();
    expect($this->kitchen->status)->toBe(KitchenStatus::Draft);

    $input = shopTestInput($over);
    if ($drop) {
        unset($input['phone']);
    }

    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', $input)
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    expect(shopTestRow($this->kitchen)['phone'])->toBeNull()
        ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['changed' => ['phone']]]);
})->with([
    '空' => [['phone' => ''], false],
]);

it('正しくない UTF-8 は空にせずに断り、今の値を残す', function (string $field, string $message): void {
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽町',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜',
        'intro' => '紹介',
    ])->save();
    $before = shopTestRow($this->kitchen);

    $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/shop/edit')
        ->put('/kitchen/shop', shopTestInput([$field => "\xFF\xFE木曽"]))
        ->assertRedirect('/kitchen/shop/edit')
        ->assertSessionHasErrors($field);

    // 画面に出るのは欄の頭の字
    expect(session('errors')->first($field))->toBe($message)
        ->and(shopTestRow($this->kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '紹介文' => ['intro', '紹介文に使えない字が入っています'],
]);

it('境目の値は通す', function (array $over): void {
    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', shopTestInput($over))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();
})->with([
    // 4 バイトの字で TEXT（65,535 バイト）に収まる上の端
    '紹介文が 65,532 バイト' => [['intro' => str_repeat("\u{1F371}", 16383)]],
]);

it('形の違う入力は断り、何も書かない', function (array $over, string $field, ?string $message = null): void {
    $before = shopTestRow($this->kitchen);

    $response = $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/shop/edit')
        ->put('/kitchen/shop', shopTestInput($over))
        ->assertRedirect('/kitchen/shop/edit')
        ->assertSessionHasErrors($field);

    if ($message !== null) {
        $response->assertSessionHasErrors([$field => $message]);
    }

    expect(shopTestRow($this->kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '店の名前が空' => [['name' => ''], 'name'],
    '紹介文が 65,536 バイト' => [['intro' => str_repeat("\u{1F371}", 16384)], 'intro', '紹介文が長すぎます'],
]);

it('店の id や状態を送っても無視し、ログインの店だけに書く。ほかの店の行は変わらない', function (?string $key): void {
    $otherKitchen = Kitchen::factory()->create(['name' => 'ほかの弁当', 'notify_email' => 'other@example.jp']);
    KitchenAccount::factory()->create(['kitchen_id' => $otherKitchen->id]);
    $before = shopTestRow($otherKitchen);

    $this->actingAs($this->owner, 'kitchen')
        ->put('/kitchen/shop', $key === null ? shopTestInput(['name' => '新しい名前']) : shopTestInput(['name' => '新しい名前', $key => $otherKitchen->id]))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    expect(shopTestRow($otherKitchen))->toBe($before)
        ->and(Kitchen::query()->findOrFail($this->kitchen->id)->name)->toBe('新しい名前')
        ->and(AuditLog::query()->sole()->target_id)->toBe((string) $this->kitchen->id);
})->with([
    'kitchen_id' => ['kitchen_id'],
]);

it('状態の列を送っても書かない', function (): void {
    $this->actingAs($this->owner, 'kitchen')
        ->put('/kitchen/shop', shopTestInput([
            'status' => KitchenStatus::Approved->value,
            'published_at' => '2026-12-01 00:00:00',
            'image_quota' => '999',
        ]))
        ->assertRedirect(route('kitchen.shop'));

    $kitchen = Kitchen::query()->findOrFail($this->kitchen->id);
    expect($kitchen->status)->toBe(KitchenStatus::Draft)
        ->and($kitchen->published_at)->toBeNull()
        ->and($kitchen->image_quota)->toBe(50);
});
