<?php

declare(strict_types=1);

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
]);

// モデルと、店 A の行（beforeEach で作った物の名前）
dataset('menu models', [
    'MenuItem' => [MenuItem::class, ['itemA', 'slotA']],
    'DailyMenu' => [DailyMenu::class, ['dailyA']],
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
});

it(':dataset の日付は、Y-m-d の字と時刻のほかを断る', function (string $class, string $column, mixed $value): void {
    expect(fn () => (new $class)->forceFill([$column => $value]))->toThrow(InvalidArgumentException::class);
})->with([
    'DailyMenu の service_date' => [DailyMenu::class, 'service_date'],
])->with([
    '時刻つきの字' => '2026-12-10 00:00:00',
]);

it('写真の public_key は配列と JSON に出さない', function (): void {
    expect($this->imageA->public_key)->toBeString()
        ->and($this->imageA->toArray())->not->toHaveKey('public_key')
        ->and($this->imageA->toJson())->not->toContain($this->imageA->public_key);
});
