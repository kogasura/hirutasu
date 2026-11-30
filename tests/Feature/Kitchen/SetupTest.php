<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Http\Requests\Kitchen\SetupRequest;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Support\Crypto\PiiCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// はじめの情報（設計書 §13-2・§11-4 の 6・K-4）。

beforeEach(function (): void {
    // 登録した直後の店（DRAFT・店名は空）と、氏名と電話をまだ入れていないオーナー
    $this->kitchen = Kitchen::factory()->create(['notify_email' => 'signup@example.jp']);
    $this->owner = KitchenAccount::factory()->create([
        'kitchen_id' => $this->kitchen->id,
        'owner_name' => null,
        'owner_phone' => null,
    ]);
});

/**
 * 正しい入力。over で一部を替える。
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function setupInput(array $over = []): array
{
    return [
        'name' => 'おんたけ弁当',
        'notify_email' => 'order@ontake.example.jp',
        'owner_name' => '木曽 はな',
        'owner_phone' => '090-1234-5678',
        ...$over,
    ];
}

/**
 * 255 字の宛先（kitchens.notify_email の長さより 1 字長い）。
 */
function setupEmail255(): string
{
    return str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 59).'.jp';
}

/**
 * kitchens と kitchen_accounts の行を、DB の生の値で返す（比べる用）。
 *
 * @return array{kitchen: array<string, mixed>, account: array<string, mixed>}
 */
function setupRows(Kitchen $kitchen, KitchenAccount $owner): array
{
    return [
        'kitchen' => (array) DB::table('kitchens')->where('id', $kitchen->id)->first(),
        'account' => (array) DB::table('kitchen_accounts')->where('id', $owner->id)->first(),
    ];
}

it('ログインしていないと、画面も保存も /kitchen/login へ戻す', function (): void {
    $before = setupRows($this->kitchen, $this->owner);

    $this->get('/kitchen/setup')->assertRedirect('/kitchen/login');
    $this->post('/kitchen/setup', setupInput())->assertRedirect('/kitchen/login');

    expect(setupRows($this->kitchen, $this->owner))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('画面に今の値を入れて出す', function (): void {
    $this->owner->forceFill(['owner_name' => '木曽 はな', 'owner_phone' => '0264-12-3456'])->save();

    $this->actingAs($this->owner->refresh(), 'kitchen')->get('/kitchen/setup')
        ->assertStatus(200)
        ->assertSee('<h1>はじめの情報</h1>', false)
        ->assertSee('action="'.route('kitchen.setup.store').'"', false)
        ->assertSee('value="signup@example.jp"', false)
        ->assertSee('value="木曽 はな"', false)
        ->assertSee('value="0264-12-3456"', false);
});

it('保存すると、店の名前と宛先を kitchens に、氏名と電話を暗号文で kitchen_accounts に書き、ホームへ戻す', function (): void {
    $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/setup')
        ->post('/kitchen/setup', setupInput())
        ->assertRedirect(route('kitchen.home'))
        ->assertSessionHasNoErrors();

    $kitchen = Kitchen::query()->findOrFail($this->kitchen->id);
    expect($kitchen->name)->toBe('おんたけ弁当')
        ->and($kitchen->notify_email)->toBe('order@ontake.example.jp')
        // 状態の列は書かない
        ->and($kitchen->status)->toBe(KitchenStatus::Draft)
        ->and($kitchen->published_at)->toBeNull();

    // 列には暗号文だけが入り、平文は入らない
    $raw = setupRows($this->kitchen, $this->owner)['account'];
    $rawJson = json_encode($raw, JSON_UNESCAPED_UNICODE);
    expect(PiiCrypto::appearsEncrypted($raw['owner_name_enc']))->toBeTrue()
        ->and(PiiCrypto::appearsEncrypted($raw['owner_phone_enc']))->toBeTrue()
        ->and($rawJson)->not->toContain('木曽')
        ->and($rawJson)->not->toContain('090-1234-5678');

    // 読むと戻る
    $owner = KitchenAccount::query()->findOrFail($this->owner->id);
    expect($owner->owner_name)->toBe('木曽 はな')
        ->and($owner->owner_phone)->toBe('090-1234-5678');
});

it('保存したら、ホームに知らせを出し、案内の帯は消える', function (): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput())
        ->assertRedirect(route('kitchen.home'));

    // テストの actingAs は前の要求のモデルを持ち続けるので、読み直してから次の要求を送る（本物の要求は毎回 DB から読む）
    $this->actingAs($this->owner->refresh(), 'kitchen')->get(route('kitchen.home'))
        ->assertStatus(200)
        ->assertSee('<h1>ホーム</h1>', false)
        ->assertSee('はじめの情報を保存しました')
        ->assertDontSee('はじめの情報がまだです');
});

it('前後の空白（全角の空白も）を落として保存する', function (): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput([
        'name' => "　おんたけ弁当\u{3000}",
        'notify_email' => ' order@ontake.example.jp　',
        'owner_name' => '　木曽 はな　',
        'owner_phone' => '　0264-12-3456 ',
    ]))->assertRedirect(route('kitchen.home'))->assertSessionHasNoErrors();

    $kitchen = Kitchen::query()->findOrFail($this->kitchen->id);
    $owner = KitchenAccount::query()->findOrFail($this->owner->id);

    expect($kitchen->name)->toBe('おんたけ弁当')
        ->and($kitchen->notify_email)->toBe('order@ontake.example.jp')
        ->and($owner->owner_name)->toBe('木曽 はな')
        ->and($owner->owner_phone)->toBe('0264-12-3456');
});

it('境目の値（50 字・254 字の宛先・10 桁と 11 桁の電話）は通す', function (array $over): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput($over))
        ->assertRedirect(route('kitchen.home'))
        ->assertSessionHasNoErrors();
})->with([
    '店の名前が 50 字' => [['name' => str_repeat('弁', 50)]],
    'お名前が 50 字' => [['owner_name' => str_repeat('名', 50)]],
    '宛先が 254 字' => [['notify_email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.jp']],
    '電話が 10 桁' => [['owner_phone' => '0312345678']],
    '電話が 11 桁' => [['owner_phone' => '09012345678']],
    // 絵文字をつなぐ ZWJ（U+200D）は通す
    '店の名前に ZWJ' => [['name' => "おんたけ\u{1F468}\u{200D}\u{1F373}弁当"]],
    'お名前に ZWJ' => [['owner_name' => "木曽\u{1F469}\u{200D}\u{1F373}はな"]],
    // 向きを変える字の範囲のすぐ外は通す
    '店の名前に狭い空白（U+202F）' => [['name' => "おんたけ\u{202F}弁当"]],
]);

it('保存すると監査に 1 行書き、metadata に PII を書かない', function (): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput())
        ->assertRedirect(route('kitchen.home'));

    $log = AuditLog::query()->sole();
    expect($log->actor_type)->toBe(ActorType::KitchenOwner)
        ->and($log->actor_id)->toBe($this->owner->id)
        ->and($log->action)->toBe('kitchen.setup_saved')
        ->and($log->target_type)->toBe('kitchen')
        ->and($log->target_id)->toBe((string) $this->kitchen->id)
        ->and($log->metadata)->toBeNull();

    $stored = json_encode(DB::table('audit_logs')->where('id', $log->id)->first(), JSON_UNESCAPED_UNICODE);
    foreach (['木曽', '090-1234-5678', 'order@ontake.example.jp', 'おんたけ弁当'] as $value) {
        expect($stored)->not->toContain($value);
    }
});

it('同じ値でもう一度保存しても、行も監査も書かない', function (): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput())
        ->assertRedirect(route('kitchen.home'));
    $before = setupRows($this->kitchen, $this->owner);

    // 書けば updated_at が変わるように、時を進めてから同じ値を送る（前後の空白は落として比べる）
    $this->travel(1)->minutes();
    $this->actingAs($this->owner->refresh(), 'kitchen')->post('/kitchen/setup', setupInput(['owner_phone' => ' 090-1234-5678　']))
        ->assertRedirect(route('kitchen.home'))
        ->assertSessionHasNoErrors();

    // 暗号文も書き直さない
    expect(setupRows($this->kitchen, $this->owner))->toBe($before)
        ->and(AuditLog::query()->where('action', 'kitchen.setup_saved')->count())->toBe(1);
});

it('1 つでも変われば保存し、監査を 1 行足す', function (array $over): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput())
        ->assertRedirect(route('kitchen.home'));

    $this->travel(1)->minutes();
    $this->actingAs($this->owner->refresh(), 'kitchen')->post('/kitchen/setup', setupInput($over))
        ->assertRedirect(route('kitchen.home'))
        ->assertSessionHasNoErrors();

    $kitchen = Kitchen::query()->findOrFail($this->kitchen->id);
    $owner = KitchenAccount::query()->findOrFail($this->owner->id);
    $expected = setupInput($over);
    expect($kitchen->name)->toBe($expected['name'])
        ->and($kitchen->notify_email)->toBe($expected['notify_email'])
        ->and($owner->owner_name)->toBe($expected['owner_name'])
        ->and($owner->owner_phone)->toBe($expected['owner_phone'])
        ->and(AuditLog::query()->where('action', 'kitchen.setup_saved')->count())->toBe(2);
})->with([
    '店の名前' => [['name' => 'ひのき弁当']],
    '宛先' => [['notify_email' => 'order2@ontake.example.jp']],
    'お名前' => [['owner_name' => '木曽 たろう']],
    '電話' => [['owner_phone' => '0264-12-3456']],
]);

it('形の違う入力は断り、何も書かない', function (array $over, string $field): void {
    $before = setupRows($this->kitchen, $this->owner);

    $this->actingAs($this->owner, 'kitchen')
        ->from('/kitchen/setup')
        ->post('/kitchen/setup', setupInput($over))
        ->assertRedirect('/kitchen/setup')
        ->assertSessionHasErrors($field);

    expect(setupRows($this->kitchen, $this->owner))->toBe($before)
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '店の名前が空' => [['name' => ''], 'name'],
    '店の名前が全角の空白だけ' => [['name' => '　　'], 'name'],
    '店の名前が無い' => [['name' => null], 'name'],
    '店の名前が配列' => [['name' => ['おんたけ弁当']], 'name'],
    '店の名前が 51 字' => [['name' => str_repeat('弁', 51)], 'name'],
    '店の名前に改行' => [['name' => "おんたけ\n弁当"], 'name'],
    '店の名前に CR' => [['name' => "おんたけ\r弁当"], 'name'],
    '店の名前にタブ' => [['name' => "おんたけ\t弁当"], 'name'],
    '店の名前に行の区切りの字' => [['name' => "おんたけ\u{2028}弁当"], 'name'],
    '店の名前に向きを変える字（U+202A）' => [['name' => "おんたけ\u{202A}弁当"], 'name'],
    '店の名前に向きを変える字（U+202E）' => [['name' => "おんたけ\u{202E}弁当"], 'name'],
    '店の名前に向きを変える字（U+2066）' => [['name' => "おんたけ\u{2066}弁当"], 'name'],
    '店の名前に向きを変える字（U+2069）' => [['name' => "おんたけ\u{2069}弁当"], 'name'],
    '宛先が空' => [['notify_email' => ''], 'notify_email'],
    '宛先に @ が無い' => [['notify_email' => 'order.example.jp'], 'notify_email'],
    '宛先に @ の後が無い' => [['notify_email' => 'order@'], 'notify_email'],
    '宛先に全角の字' => [['notify_email' => 'ｏｒｄｅｒ@example.jp'], 'notify_email'],
    '宛先に日本語のドメイン' => [['notify_email' => 'order@弁当.jp'], 'notify_email'],
    '宛先の中に空白' => [['notify_email' => 'or der@example.jp'], 'notify_email'],
    // 255 字は max:254 でも email:filter でも落ちる。どちらで落ちたかは見ない
    '宛先が 255 字' => fn (): array => [['notify_email' => setupEmail255()], 'notify_email'],
    'お名前が空' => [['owner_name' => ''], 'owner_name'],
    'お名前が 51 字' => [['owner_name' => str_repeat('名', 51)], 'owner_name'],
    'お名前に改行' => [['owner_name' => "木曽\nはな"], 'owner_name'],
    'お名前に向きを変える字（U+202E）' => [['owner_name' => "木曽\u{202E}はな"], 'owner_name'],
    '電話が空' => [['owner_phone' => ''], 'owner_phone'],
    '電話が 0 で始まらない' => [['owner_phone' => '9012345678'], 'owner_phone'],
    '電話が 9 桁' => [['owner_phone' => '012345678'], 'owner_phone'],
    '電話が 12 桁' => [['owner_phone' => '090123456789'], 'owner_phone'],
    '電話が全角の数字' => [['owner_phone' => '０９０１２３４５６７８'], 'owner_phone'],
    '電話のハイフンが続く' => [['owner_phone' => '090--1234-5678'], 'owner_phone'],
    '電話のハイフンが後ろ' => [['owner_phone' => '09012345678-'], 'owner_phone'],
    '電話に字' => [['owner_phone' => '090-abcd-5678'], 'owner_phone'],
    '電話が配列' => [['owner_phone' => ['09012345678']], 'owner_phone'],
]);

it('宛先の 255 字の例は本当に 255 字', function (): void {
    expect(strlen(setupEmail255()))->toBe(255);
});

it('店の id を送っても無視し、ログインの店に書く。ほかの店とオーナーの行は変わらない', function (?string $key): void {
    $otherKitchen = Kitchen::factory()->create(['name' => 'ほかの弁当', 'notify_email' => 'other@example.jp']);
    $otherOwner = KitchenAccount::factory()->create(['kitchen_id' => $otherKitchen->id]);
    $before = setupRows($otherKitchen, $otherOwner);

    $this->actingAs($this->owner, 'kitchen')
        ->post('/kitchen/setup', $key === null ? setupInput() : setupInput([$key => $otherKitchen->id]))
        ->assertRedirect(route('kitchen.home'));

    expect(setupRows($otherKitchen, $otherOwner))->toBe($before)
        ->and(Kitchen::query()->findOrFail($this->kitchen->id)->name)->toBe('おんたけ弁当')
        ->and(KitchenAccount::query()->findOrFail($this->owner->id)->kitchen_id)->toBe($this->kitchen->id)
        ->and(AuditLog::query()->sole()->target_id)->toBe((string) $this->kitchen->id);
})->with([
    '店の id を送らない' => [null],
    'kitchen_id' => ['kitchen_id'],
    'kitchenId' => ['kitchenId'],
    'id' => ['id'],
]);

it('FormRequest の規則に店の id が無い', function (): void {
    expect(array_keys((new SetupRequest)->rules()))->toBe(['name', 'notify_email', 'owner_name', 'owner_phone']);
});
