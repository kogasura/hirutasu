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
use InvalidArgumentException;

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

// JST の日付の列を持つモデルと、日付のほかに書く値（beforeEach の後に作る）
dataset('jst date columns', [
    'DailyMenu の service_date' => [DailyMenu::class, 'service_date', fn (): array => ['menu_item_id' => $this->slotA->id, 'name' => '生姜焼き弁当']],
    'KitchenClosure の date' => [KitchenClosure::class, 'date', fn (): array => []],
]);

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

describe('店 A の文脈で', function (): void {
    beforeEach(function (): void {
        app(KitchenContext::class)->set($this->ownerA);
    });

    it(':dataset は文脈の店の行だけが出る', function (string $class, array $own): void {
        expect($class::query()->orderBy('id')->pluck('id')->all())
            ->toBe(array_map(fn (string $name): int => $this->{$name}->id, $own));
    })->with('menu models');

    it('文脈の店の品目は、写真と日替わりも文脈の店の物だけを引く', function (): void {
        expect(MenuItem::query()->findOrFail($this->itemA->id)->image?->id)->toBe($this->imageA->id)
            ->and(MenuItem::query()->findOrFail($this->slotA->id)->dailyMenus->pluck('id')->all())->toBe([$this->dailyA->id]);
    });

    it('文脈を張って作ると、kitchen_id に文脈の店の id が入る', function (): void {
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

    it('品目を soft delete すると一覧から消え、行は残る', function (): void {
        MenuItem::query()->findOrFail($this->itemA->id)->delete();

        expect(MenuItem::query()->pluck('id')->all())->toBe([$this->slotA->id])
            ->and(DB::table('menu_items')->where('id', $this->itemA->id)->value('deleted_at'))->not->toBeNull();
    });

    it('品目の既定は飲食料品・日替わりでない・休みでなく、休みにすると読み直しても休み', function (): void {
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

    it(':dataset の日付は、UTC の時刻なら JST の日付にし、Y-m-d の字ならそのまま書く', function (string $class, string $column, array $row): void {
        // UTC の 2026-12-10 15:00 は JST では次の日（2026-12-11 00:00）
        $fromInstant = new $class;
        $fromInstant->forceFill([...$row, $column => CarbonImmutable::parse('2026-12-10 15:00:00', 'UTC')])->save();
        $fromString = new $class;
        $fromString->forceFill([...$row, $column => '2026-12-10'])->save();

        expect(DB::table($fromInstant->getTable())->where('id', $fromInstant->id)->value($column))->toBe('2026-12-11')
            ->and(DB::table($fromString->getTable())->where('id', $fromString->id)->value($column))->toBe('2026-12-10');
    })->with('jst date columns');

    it('日替わりの枠を soft delete すると、日替わりの品名から枠を引くと null', function (): void {
        MenuItem::query()->findOrFail($this->slotA->id)->delete();

        expect(DailyMenu::query()->findOrFail($this->dailyA->id)->menuItem)->toBeNull();
    });

    it('写真と日替わりの品名から、品目を引ける', function (): void {
        expect(MenuItemImage::query()->findOrFail($this->imageA->id)->menuItem?->id)->toBe($this->itemA->id)
            ->and(DailyMenu::query()->findOrFail($this->dailyA->id)->menuItem?->id)->toBe($this->slotA->id);
    });

    it('品目の日時の列は UTC で書く', function (): void {
        $item = MenuItem::query()->findOrFail($this->itemA->id);
        $item->forceFill(['deleted_at' => CarbonImmutable::parse('2026-12-10 00:00:00.123456', 'Asia/Tokyo')])->save();

        expect(DB::table('menu_items')->where('id', $item->id)->value('deleted_at'))->toBe('2026-12-09 15:00:00.123456');
    });
});

it('品目は作った直後から、既定の飲食料品・日替わりでない・休みでない・並びの 0 を持つ', function (): void {
    $item = new MenuItem;

    expect($item->tax_category)->toBe(TaxCategory::Reduced)
        ->and($item->is_daily)->toBeFalse()
        ->and($item->is_resting)->toBeFalse()
        ->and($item->sort_order)->toBe(0);
});

it(':dataset の日付は、Y-m-d の字と時刻のほかを断る', function (string $class, string $column, mixed $value): void {
    expect(fn () => (new $class)->forceFill([$column => $value]))->toThrow(InvalidArgumentException::class);
})->with([
    'DailyMenu の service_date' => [DailyMenu::class, 'service_date'],
    'KitchenClosure の date' => [KitchenClosure::class, 'date'],
])->with([
    '月が 1 桁' => '2026-1-10',
    '区切りが /' => '2026/12/10',
    '無い日' => '2026-02-30',
    '時刻つきの字' => '2026-12-10 00:00:00',
    '空の字' => '',
    '数' => 20261210,
    'null' => null,
]);

it('写真の public_key は配列と JSON に出さない', function (): void {
    expect($this->imageA->public_key)->toBeString()
        ->and($this->imageA->toArray())->not->toHaveKey('public_key')
        ->and($this->imageA->toJson())->not->toContain($this->imageA->public_key);
});

it('写真と日替わりの factory は、品目を渡さなければ品目を作り、その店の id を kitchen_id に入れる', function (string $class): void {
    // kitchen_id が品目の店とずれれば複合 FK が、無ければ BelongsToKitchen が断るので、作れた時点でそろっている
    expect($class::factory()->create()->kitchen_id)->toBeInt();
})->with([MenuItemImage::class, DailyMenu::class]);
