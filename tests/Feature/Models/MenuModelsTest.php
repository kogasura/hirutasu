<?php

declare(strict_types=1);

use App\Domain\Menu\TaxCategory;
use App\Domain\Time\JstDate;
use App\Models\DailyMenu;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Support\Kitchen\KitchenContext;
use App\Support\Kitchen\KitchenContextMissing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| メニューと休業日のモデル（設計書 §10-3・§11-2 の 1）。店の持ち物なので、店の文脈で絞って引く。
| 行は factory で作る。文脈を張る前なので、kitchen_id（写真と日替わりは forItem の品目）を渡す。
*/

beforeEach(function (): void {
    $this->kitchenA = Kitchen::factory()->create();
    $this->kitchenB = Kitchen::factory()->create();
    $this->ownerA = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchenA->id]);

    $this->itemA = MenuItem::factory()->create(['kitchen_id' => $this->kitchenA->id, 'name' => '店 A の弁当']);
    $this->itemB = MenuItem::factory()->create(['kitchen_id' => $this->kitchenB->id, 'name' => '店 B の弁当']);
    $this->slotA = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchenA->id]);
    $this->slotB = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchenB->id]);

    $this->imageA = MenuItemImage::factory()->forItem($this->itemA)->create();
    $this->imageB = MenuItemImage::factory()->forItem($this->itemB)->create();
    $this->dailyA = DailyMenu::factory()->forItem($this->slotA)->create();
    $this->dailyB = DailyMenu::factory()->forItem($this->slotB)->create();
    $this->closureA = KitchenClosure::factory()->create(['kitchen_id' => $this->kitchenA->id]);
    $this->closureB = KitchenClosure::factory()->create(['kitchen_id' => $this->kitchenB->id]);
});

// モデルと、店 A の行（beforeEach で作った物の名前）
dataset('menu models', [
    'MenuItem' => [MenuItem::class, ['itemA', 'slotA']],
    'MenuItemImage' => [MenuItemImage::class, ['imageA']],
    'DailyMenu' => [DailyMenu::class, ['dailyA']],
    'KitchenClosure' => [KitchenClosure::class, ['closureA']],
]);

it(':dataset は店の文脈が無いと引けない', function (string $class): void {
    expect(fn () => $class::query()->get())->toThrow(KitchenContextMissing::class);
})->with('menu models');

it(':dataset は文脈の店の行だけが出る', function (string $class, array $own): void {
    app(KitchenContext::class)->set($this->ownerA);

    expect($class::query()->orderBy('id')->pluck('id')->all())
        ->toBe(array_map(fn (string $name): int => $this->{$name}->id, $own));
})->with('menu models');

it('文脈の店の品目は、写真と日替わりも文脈の店の物だけを引く', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    expect(MenuItem::query()->findOrFail($this->itemA->id)->image?->id)->toBe($this->imageA->id)
        ->and(MenuItem::query()->findOrFail($this->slotA->id)->dailyMenus->pluck('id')->all())->toBe([$this->dailyA->id])
        ->and(MenuItem::query()->find($this->itemB->id))->toBeNull();
});

it('文脈を張って作ると、kitchen_id に文脈の店の id が入る', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    $item = new MenuItem;
    $item->forceFill(['name' => '鮭弁当', 'unit_price' => 650])->save();

    $image = new MenuItemImage;
    $image->forceFill([
        'menu_item_id' => $item->id,
        'public_key' => str_repeat('k', 32),
        'content_type' => 'image/jpeg',
        'byte_size' => 2048,
    ])->save();

    $daily = new DailyMenu;
    $daily->forceFill(['menu_item_id' => $this->slotA->id, 'service_date' => '2026-12-11', 'name' => '生姜焼き弁当'])->save();

    $closure = new KitchenClosure;
    $closure->forceFill(['date' => '2026-12-30'])->save();

    foreach (['menu_items' => $item, 'menu_item_images' => $image, 'daily_menus' => $daily, 'kitchen_closures' => $closure] as $table => $model) {
        expect(DB::table($table)->where('id', $model->id)->value('kitchen_id'))->toBe($this->kitchenA->id);
    }
});

it('文脈と違う店の kitchen_id では作れない', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    $item = new MenuItem;

    expect(fn () => $item->forceFill(['kitchen_id' => $this->kitchenB->id, 'name' => '鮭弁当', 'unit_price' => 650])->save())
        ->toThrow(LogicException::class, '文脈と違う店の行は作れません。');

    expect(DB::table('menu_items')->where('name', '鮭弁当')->exists())->toBeFalse();
});

it('品目を soft delete すると一覧から消え、行は残る', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    MenuItem::query()->findOrFail($this->itemA->id)->delete();

    expect(MenuItem::query()->pluck('id')->all())->toBe([$this->slotA->id])
        ->and(DB::table('menu_items')->where('id', $this->itemA->id)->value('deleted_at'))->not->toBeNull();
});

it('品目の既定は飲食料品・日替わりでない・休みでなく、休みにすると読み直しても休み', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    $item = new MenuItem;
    $item->forceFill(['name' => '鮭弁当', 'unit_price' => 650])->save();
    $read = MenuItem::query()->findOrFail($item->id);

    expect($read->tax_category)->toBe(TaxCategory::Reduced)
        ->and($read->is_daily)->toBeFalse()
        ->and($read->is_resting)->toBeFalse()
        ->and($read->sort_order)->toBe(0);

    $read->forceFill(['is_resting' => true, 'tax_category' => TaxCategory::Standard])->save();

    expect(DB::table('menu_items')->where('id', $item->id)->first(['is_resting', 'tax_category']))
        ->toEqual((object) ['is_resting' => 1, 'tax_category' => 'STANDARD']);

    $reread = MenuItem::query()->findOrFail($item->id);
    expect($reread->is_resting)->toBeTrue()
        ->and($reread->tax_category)->toBe(TaxCategory::Standard);
});

it('DailyMenu の service_date と KitchenClosure の date は、JST の日付のまま書いて読む', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    // JST の 2026-12-10 00:00 は UTC では前の日（2026-12-09 15:00）。UTC に直すと日がずれる
    $day = CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Tokyo');

    $daily = new DailyMenu;
    $daily->forceFill(['menu_item_id' => $this->slotA->id, 'service_date' => $day, 'name' => '生姜焼き弁当'])->save();
    $closure = new KitchenClosure;
    $closure->forceFill(['date' => $day])->save();

    expect(DB::table('daily_menus')->where('id', $daily->id)->value('service_date'))->toBe('2026-12-10')
        ->and(DB::table('kitchen_closures')->where('id', $closure->id)->value('date'))->toBe('2026-12-10');

    expect(JstDate::dateOf(DailyMenu::query()->findOrFail($daily->id)->service_date))->toBe('2026-12-10')
        ->and(JstDate::dateOf(KitchenClosure::query()->findOrFail($closure->id)->date))->toBe('2026-12-10');
});

it('品目の日時の列は UTC で書く', function (): void {
    app(KitchenContext::class)->set($this->ownerA);

    $item = MenuItem::query()->findOrFail($this->itemA->id);
    $item->forceFill(['deleted_at' => CarbonImmutable::parse('2026-12-10 00:00:00.123456', 'Asia/Tokyo')])->save();

    expect(DB::table('menu_items')->where('id', $item->id)->value('deleted_at'))->toBe('2026-12-09 15:00:00.123456');
});

it('KitchenClosure は updated_at を持たずに作れる', function (): void {
    expect($this->closureA->getAttributes())->not->toHaveKey('updated_at')
        ->and(DB::table('kitchen_closures')->where('id', $this->closureA->id)->value('created_at'))->toBeString();
});

it('写真の public_key は配列と JSON に出さない', function (): void {
    expect($this->imageA->public_key)->toBeString()
        ->and($this->imageA->toArray())->not->toHaveKey('public_key')
        ->and($this->imageA->toJson())->not->toContain($this->imageA->public_key);
});

it('写真と日替わりの factory は、品目を渡さなければ品目を作り、その店の id を kitchen_id に入れる', function (string $class): void {
    $model = $class::factory()->create();
    $itemKitchenId = DB::table('menu_items')->where('id', $model->menu_item_id)->value('kitchen_id');

    expect($model->kitchen_id)->toBe($itemKitchenId);
})->with([MenuItemImage::class, DailyMenu::class]);
