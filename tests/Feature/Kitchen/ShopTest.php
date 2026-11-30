<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Http\Requests\Kitchen\ShopRequest;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// お店（設計書 §13-2・§6-2 K-3・K-9）。お店の情報・営業する曜日・いまのお店・運営の連絡先。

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
        'closed_days_text' => '日曜・祝日',
        'intro' => "木曽のお米で作ります。\n毎朝炊きます。",
        'business_weekdays' => ['1', '2', '3', '4', '5', '6'],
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
 * 255 字の宛先（kitchens.notify_email の長さより 1 字長い）。
 */
function shopTestEmail255(): string
{
    return str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 59).'.jp';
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

it('ログインしていないと、画面も保存も /kitchen/login へ戻し、何も書かない', function (): void {
    $before = shopTestRow($this->kitchen);

    $this->get('/kitchen/shop')->assertRedirect('/kitchen/login');
    $this->put('/kitchen/shop', shopTestInput())->assertRedirect('/kitchen/login');

    expect(shopTestRow($this->kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('画面に今の値の入った form と、いまのお店を出す', function (): void {
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽郡木曽町福島 1-2',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜14:00',
        'closed_days_text' => '日曜・祝日',
        'intro' => '木曽のお米で作ります',
        // 月・水・金（1＋4＋16）
        'business_weekdays' => 21,
    ])->save();

    $response = $this->actingAs($this->owner, 'kitchen')->get('/kitchen/shop')
        ->assertStatus(200)
        ->assertSee('<h1>お店</h1>', false)
        ->assertSee('action="'.route('kitchen.shop.update').'"', false)
        ->assertSee('name="_method" value="PUT"', false)
        ->assertSee('value="おんたけ弁当"', false)
        ->assertSee('value="order@ontake.example.jp"', false)
        ->assertSee('value="0264-12-3456"', false)
        ->assertSee('<option value="20" selected>長野県</option>', false)
        ->assertSee('value="木曽郡木曽町福島 1-2"', false)
        ->assertSee('value="6:00〜14:00"', false)
        ->assertSee('value="日曜・祝日"', false)
        ->assertSee('>木曽のお米で作ります</textarea>', false)
        // いまのお店: 登録した直後は準備中で、公開していない
        ->assertSee('いまのお店')
        ->assertSee('準備中')
        ->assertSee('公開していない')
        // 始める前の店には、お店を始めるへの口を置き、公開を出す切り替えは置かない（StartTest・PublishTest で詳しく見る）
        ->assertSee('href="'.route('kitchen.start').'"', false)
        ->assertDontSee('action="'.route('kitchen.shop.publish').'"', false);

    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    foreach ([1 => true, 2 => false, 3 => true, 4 => false, 5 => true, 6 => false, 7 => false] as $day => $checked) {
        $box = $dom->getElementById('f-business_weekdays-'.$day);
        expect($box?->getAttribute('name'))->toBe('business_weekdays[]')
            ->and($box?->getAttribute('value'))->toBe((string) $day)
            ->and($box?->hasAttribute('checked'))->toBe($checked);
    }
});

it('公開している店は「公開中」、止められた店は「止められています」と出す', function (array $attributes, string $status, string $published): void {
    $kitchen = Kitchen::factory()->create(['name' => '公開の弁当', ...$attributes]);
    $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);

    $this->actingAs($owner, 'kitchen')->get('/kitchen/shop')
        ->assertStatus(200)
        ->assertSee($status)
        ->assertSee($published);
})->with([
    '公開している' => fn (): array => [['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto, 'published_at' => CarbonImmutable::now('UTC')], '始めています', '公開中'],
    '始めたが公開していない' => [['status' => KitchenStatus::Approved, 'approved_via' => ApprovedVia::Auto], '始めています', '公開していない'],
    '止められている' => fn (): array => [['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => CarbonImmutable::now('UTC')], '止められています', '公開していない'],
]);

it('運営のメールが config にあれば運営の連絡先を出し、無ければ出さない', function (): void {
    config(['hirutasu.operator_notify_email' => 'help@hirutasu.example.jp']);

    $this->actingAs($this->owner, 'kitchen')->get('/kitchen/shop')
        ->assertSee('運営の連絡先')
        ->assertSee('href="mailto:help@hirutasu.example.jp"', false);

    config(['hirutasu.operator_notify_email' => null]);

    $this->actingAs($this->owner, 'kitchen')->get('/kitchen/shop')
        ->assertStatus(200)
        ->assertDontSee('運営の連絡先');
});

it('下のナビに「お店」が出て、この画面で今いる所の印が付く', function (string $path, bool $current): void {
    $response = $this->actingAs($this->owner, 'kitchen')->get($path)->assertStatus(200);

    $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    $link = $dom->querySelector('nav.tabbar a[href="'.route('kitchen.shop').'"]');

    expect(trim((string) $link?->textContent))->toBe('お店')
        ->and($link?->getAttribute('aria-current'))->toBe($current ? 'page' : null);
})->with([
    'お店の画面' => ['/kitchen/shop', true],
    // ほかの画面（ホーム）でも出る。今いる所の印は付かない
    'ホーム' => ['/kitchen', false],
]);

it('保存すると、店の行に書いてお店の画面へ戻し、知らせを出す', function (): void {
    $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/shop')
        ->put('/kitchen/shop', shopTestInput())
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    $kitchen = Kitchen::query()->findOrFail($this->kitchen->id);
    expect($kitchen->name)->toBe('おんたけ弁当')
        ->and($kitchen->notify_email)->toBe('order@ontake.example.jp')
        ->and($kitchen->prefecture)->toBe(20)
        ->and($kitchen->address)->toBe('木曽郡木曽町福島 1-2')
        ->and($kitchen->phone)->toBe('0264-12-3456')
        ->and($kitchen->hours)->toBe('6:00〜14:00')
        ->and($kitchen->closed_days_text)->toBe('日曜・祝日')
        ->and($kitchen->intro)->toBe("木曽のお米で作ります。\n毎朝炊きます。")
        // 月〜土（1＋2＋4＋8＋16＋32）
        ->and($kitchen->business_weekdays)->toBe(63);

    $this->actingAs($this->owner->refresh(), 'kitchen')->get('/kitchen/shop')
        ->assertSee('保存しました');
});

it('保存すると監査に 1 行書き、metadata は変えた欄の名前だけ', function (): void {
    $this->actingAs($this->owner, 'kitchen')
        ->put('/kitchen/shop', shopTestInput(['name' => 'おんたけ弁当（本店）']))
        ->assertRedirect(route('kitchen.shop'));

    $log = AuditLog::query()->sole();
    expect($log->actor_type)->toBe(ActorType::KitchenOwner)
        ->and($log->actor_id)->toBe($this->owner->id)
        ->and($log->action)->toBe('kitchen.shop_updated')
        ->and($log->target_type)->toBe('kitchen')
        ->and($log->target_id)->toBe((string) $this->kitchen->id)
        // notify_email は前と同じ値なので入らない。並びは書いた順
        ->and($log->metadata)->toBe(['detail' => ['changed' => [
            'name', 'prefecture', 'address', 'phone', 'hours', 'closed_days_text', 'intro', 'business_weekdays',
        ]]]);

    // 値は監査に残さない
    $stored = json_encode(DB::table('audit_logs')->where('id', $log->id)->first(), JSON_UNESCAPED_UNICODE);
    foreach (['おんたけ', '0264-12-3456', 'order@ontake.example.jp', '木曽'] as $value) {
        expect($stored)->not->toContain($value);
    }
});

it('1 つの欄だけ変えると、metadata はその欄の名前だけ', function (): void {
    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', shopTestInput())
        ->assertRedirect(route('kitchen.shop'));
    $first = AuditLog::query()->sole();

    $this->actingAs($this->owner->refresh(), 'kitchen')
        ->put('/kitchen/shop', shopTestInput(['hours' => '5:30〜13:00']))
        ->assertRedirect(route('kitchen.shop'));

    expect(AuditLog::query()->whereKeyNot($first->id)->sole()->metadata)->toBe(['detail' => ['changed' => ['hours']]])
        ->and(Kitchen::query()->findOrFail($this->kitchen->id)->hours)->toBe('5:30〜13:00');
});

it('何も変わらなければ、行も監査も書かない', function (): void {
    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', shopTestInput())
        ->assertRedirect(route('kitchen.shop'));
    expect(AuditLog::query()->count())->toBe(1);
    $before = shopTestRow($this->kitchen);

    $this->travel(1)->minutes();

    // 前後の空白や改行の形が違っても、落とした後が同じなら変わらない
    $this->actingAs($this->owner->refresh(), 'kitchen')
        ->put('/kitchen/shop', shopTestInput([
            'name' => '　おんたけ弁当 ',
            'intro' => "木曽のお米で作ります。\r\n毎朝炊きます。\n",
            'business_weekdays' => ['6', '5', '4', '3', '2', '1', '1'],
        ]))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    expect(shopTestRow($this->kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(1);
});

it('任意の欄を空にすると NULL にし、曜日を 1 つも選ばないと 0 にする', function (): void {
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽町',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜',
        'closed_days_text' => '日曜',
        'intro' => '紹介',
    ])->save();

    $input = shopTestInput([
        'prefecture' => '',
        'address' => '　',
        'phone' => '',
        'hours' => '',
        'closed_days_text' => '',
        'intro' => "\n",
    ]);
    unset($input['business_weekdays']);

    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', $input)
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    $row = shopTestRow($this->kitchen);
    expect($row['prefecture'])->toBeNull()
        ->and($row['address'])->toBeNull()
        ->and($row['phone'])->toBeNull()
        ->and($row['hours'])->toBeNull()
        ->and($row['closed_days_text'])->toBeNull()
        ->and($row['intro'])->toBeNull()
        ->and($row['business_weekdays'])->toBe(0);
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
        ->from('/kitchen/shop')
        ->put('/kitchen/shop', $input)
        ->assertRedirect('/kitchen/shop')
        ->assertSessionHasErrors(['phone' => '電話を入れてください']);

    expect(shopTestRow($kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '公開している' => ['published'],
    '始めたが公開していない' => ['approved'],
    '止められている' => ['suspended'],
])->with([
    '空' => [['phone' => ''], false],
    '全角の空白だけ' => [['phone' => '　'], false],
    '送らない' => [[], true],
]);

it('お店を始めた後の店も、電話が入っていれば保存する', function (string $state): void {
    $kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当', 'notify_email' => 'order@ontake.example.jp', ...shopTestStarted($state)]);
    $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);

    $this->actingAs($owner, 'kitchen')
        ->put('/kitchen/shop', shopTestInput(['phone' => '090-1234-5678']))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    expect(shopTestRow($kitchen)['phone'])->toBe('090-1234-5678');
})->with([
    '始めている' => ['approved'],
    '止められている' => ['suspended'],
]);

it('準備中（DRAFT）の店は、電話を空にできる', function (array $over, bool $drop): void {
    // 電話のほかは入力と同じ値にしておき、変わるのが電話だけになるようにする
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽郡木曽町福島 1-2',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜14:00',
        'closed_days_text' => '日曜・祝日',
        'intro' => "木曽のお米で作ります。\n毎朝炊きます。",
        'business_weekdays' => 63,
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
    '送らない' => [[], true],
]);

it('紹介文は行頭の字下げと途中の空の行を残し、前後の改行と行末の空白だけを落とす', function (string $input, ?string $saved): void {
    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', shopTestInput(['intro' => $input]))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();

    expect(shopTestRow($this->kitchen)['intro'])->toBe($saved);
})->with([
    '段落ごとの全角の字下げ' => ["　木曽のお米で作ります。\n　毎朝炊きます。", "　木曽のお米で作ります。\n　毎朝炊きます。"],
    '前後の改行と行末の空白' => ["\r\n\n　木曽のお米で作ります。　 \r\n\n　毎朝炊きます。\u{200B}\n\n", "　木曽のお米で作ります。\n\n　毎朝炊きます。"],
    '空白だけの行が前にある' => ["　\n \n　木曽のお米", '　木曽のお米'],
    '空白と改行だけ' => ["　\n \u{3000}\r\n", null],
]);

it('正しくない UTF-8 は空にせずに断り、今の値を残す', function (string $field, string $message): void {
    $this->kitchen->forceFill([
        'prefecture' => 20,
        'address' => '木曽町',
        'phone' => '0264-12-3456',
        'hours' => '6:00〜',
        'closed_days_text' => '日曜',
        'intro' => '紹介',
    ])->save();
    $before = shopTestRow($this->kitchen);

    $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/shop')
        ->put('/kitchen/shop', shopTestInput([$field => "\xFF\xFE木曽"]))
        ->assertRedirect('/kitchen/shop')
        ->assertSessionHasErrors($field);

    // 画面に出るのは欄の頭の字
    expect(session('errors')->first($field))->toBe($message)
        ->and(shopTestRow($this->kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '店の名前' => ['name', '店の名前に使えない字が入っています'],
    '宛先' => ['notify_email', '発注の知らせの宛先に使えない字が入っています'],
    '都道府県' => ['prefecture', '都道府県を選んでください'],
    '所在地' => ['address', '所在地に使えない字が入っています'],
    '電話' => ['phone', '電話に使えない字が入っています'],
    '営業時間' => ['hours', '営業時間に使えない字が入っています'],
    '定休日' => ['closed_days_text', '定休日に使えない字が入っています'],
    '紹介文' => ['intro', '紹介文に使えない字が入っています'],
]);

it('境目の値は通す', function (array $over): void {
    $this->actingAs($this->owner, 'kitchen')->put('/kitchen/shop', shopTestInput($over))
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors();
})->with([
    '店の名前が 50 字' => [['name' => str_repeat('弁', 50)]],
    '宛先が 254 字' => [['notify_email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.jp']],
    '都道府県が 1' => [['prefecture' => '1']],
    '都道府県が 47' => [['prefecture' => '47']],
    '所在地が 255 字' => [['address' => str_repeat('所', 255)]],
    '電話が 10 桁' => [['phone' => '0312345678']],
    '電話が 11 桁' => [['phone' => '09012345678']],
    '営業時間が 100 字' => [['hours' => str_repeat('時', 100)]],
    '定休日が 100 字' => [['closed_days_text' => str_repeat('休', 100)]],
    // 4 バイトの字で TEXT（65,535 バイト）に収まる上の端
    '紹介文が 65,532 バイト' => [['intro' => str_repeat("\u{1F371}", 16383)]],
    '紹介文に改行' => [['intro' => "1 行目\n2 行目\r\n3 行目"]],
    '曜日が全部' => [['business_weekdays' => ['1', '2', '3', '4', '5', '6', '7']]],
    // 絵文字をつなぐ ZWJ（U+200D）は通す
    '店の名前に ZWJ' => [['name' => "おんたけ\u{1F468}\u{200D}\u{1F373}弁当"]],
]);

it('形の違う入力は断り、何も書かない', function (array $over, string $field, ?string $message = null): void {
    $before = shopTestRow($this->kitchen);

    $response = $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/shop')
        ->put('/kitchen/shop', shopTestInput($over))
        ->assertRedirect('/kitchen/shop')
        ->assertSessionHasErrors($field);

    if ($message !== null) {
        $response->assertSessionHasErrors([$field => $message]);
    }

    expect(shopTestRow($this->kitchen))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '店の名前が空' => [['name' => ''], 'name'],
    '店の名前が全角の空白だけ' => [['name' => '　　'], 'name'],
    '店の名前が無い' => [['name' => null], 'name'],
    '店の名前が配列' => [['name' => ['おんたけ弁当']], 'name'],
    '店の名前が 51 字' => [['name' => str_repeat('弁', 51)], 'name'],
    '店の名前に改行' => [['name' => "おんたけ\n弁当"], 'name', '店の名前に使えない字が入っています'],
    '店の名前にタブ' => [['name' => "おんたけ\t弁当"], 'name', '店の名前に使えない字が入っています'],
    '店の名前に向きを変える字（U+202E）' => [['name' => "おんたけ\u{202E}弁当"], 'name', '店の名前に使えない字が入っています'],
    '宛先が空' => [['notify_email' => ''], 'notify_email'],
    '宛先に @ が無い' => [['notify_email' => 'order.example.jp'], 'notify_email'],
    '宛先に全角の字' => [['notify_email' => 'ｏｒｄｅｒ@example.jp'], 'notify_email'],
    '宛先に日本語のドメイン' => [['notify_email' => 'order@弁当.jp'], 'notify_email'],
    '宛先が 255 字' => fn (): array => [['notify_email' => shopTestEmail255()], 'notify_email'],
    '都道府県が 0' => [['prefecture' => '0'], 'prefecture'],
    '都道府県が 48' => [['prefecture' => '48'], 'prefecture'],
    '都道府県が字' => [['prefecture' => '長野県'], 'prefecture'],
    '都道府県が小数' => [['prefecture' => '20.0'], 'prefecture'],
    '都道府県が配列' => [['prefecture' => ['20']], 'prefecture'],
    '所在地が 256 字' => [['address' => str_repeat('所', 256)], 'address'],
    '所在地に改行' => [['address' => "木曽町\n福島"], 'address', '所在地に使えない字が入っています'],
    '所在地に向きを変える字（U+2066）' => [['address' => "木曽町\u{2066}福島"], 'address', '所在地に使えない字が入っています'],
    '電話が 0 で始まらない' => [['phone' => '9012345678'], 'phone'],
    '電話が 9 桁' => [['phone' => '012345678'], 'phone'],
    '電話が 12 桁' => [['phone' => '090123456789'], 'phone'],
    '電話のハイフンが続く' => [['phone' => '090--1234-5678'], 'phone'],
    '電話が 21 字（列の長さを越える）' => [['phone' => '0-9-0-1-2-3-4-5-6-7-8'], 'phone'],
    '電話に字' => [['phone' => '090-abcd-5678'], 'phone'],
    '電話が配列' => [['phone' => ['09012345678']], 'phone'],
    '営業時間が 101 字' => [['hours' => str_repeat('時', 101)], 'hours'],
    '営業時間に改行' => [['hours' => "6:00\n14:00"], 'hours', '営業時間に使えない字が入っています'],
    '定休日が 101 字' => [['closed_days_text' => str_repeat('休', 101)], 'closed_days_text'],
    '定休日に行の区切りの字' => [['closed_days_text' => "日曜\u{2028}祝日"], 'closed_days_text', '定休日に使えない字が入っています'],
    '紹介文に制御文字（NUL）' => [['intro' => "木曽\u{0000}のお米"], 'intro', '紹介文に使えない字が入っています'],
    '紹介文にタブ' => [['intro' => "木曽\tのお米"], 'intro', '紹介文に使えない字が入っています'],
    '紹介文に向きを変える字（U+202E）' => [['intro' => "木曽\u{202E}のお米"], 'intro', '紹介文に使えない字が入っています'],
    '紹介文が 65,536 バイト' => [['intro' => str_repeat("\u{1F371}", 16384)], 'intro', '紹介文が長すぎます'],
    '紹介文が配列' => [['intro' => ['紹介']], 'intro'],
    '曜日が 0' => [['business_weekdays' => ['0']], 'business_weekdays.0'],
    '曜日が 8' => [['business_weekdays' => ['8']], 'business_weekdays.0'],
    '曜日が字' => [['business_weekdays' => ['月']], 'business_weekdays.0'],
    '曜日が配列でない' => [['business_weekdays' => '1'], 'business_weekdays'],
    '曜日が 8 つ' => [['business_weekdays' => ['1', '2', '3', '4', '5', '6', '7', '1']], 'business_weekdays'],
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
    '店の id を送らない' => [null],
    'kitchen_id' => ['kitchen_id'],
    'kitchenId' => ['kitchenId'],
    'id' => ['id'],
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

it('FormRequest の規則に店の id と状態の列が無い', function (): void {
    expect(array_keys((new ShopRequest)->rules()))->toEqualCanonicalizing([
        'name', 'notify_email', 'prefecture', 'phone', 'intro', 'business_weekdays', 'business_weekdays.*',
        'address', 'hours', 'closed_days_text',
    ]);
});
