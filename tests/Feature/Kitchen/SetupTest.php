<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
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

it('保存すると、店の名前と宛先を kitchens に、氏名と電話を暗号文で kitchen_accounts に書き、監査に 1 行書いてホームへ戻す', function (): void {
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

    // 監査に 1 行書き、metadata に PII を書かない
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

it('境目の値（50 字の店の名前）は通す', function (array $over): void {
    $this->actingAs($this->owner, 'kitchen')->post('/kitchen/setup', setupInput($over))
        ->assertRedirect(route('kitchen.home'))
        ->assertSessionHasNoErrors();
})->with([
    '店の名前が 50 字' => [['name' => str_repeat('弁', 50)]],
]);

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
    '電話が 0 で始まらない' => [['owner_phone' => '9012345678'], 'owner_phone'],
]);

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
    'kitchen_id' => ['kitchen_id'],
]);
