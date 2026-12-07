<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 日替わりを一旦なくした（D-53・ユーザーの決定 2026-12-03）ことを、オーナーの組の HTTP で確かめる。
| 品目の form は日替わりの枠の印（is_daily）を受けない。
| 表（daily_menus）と列（menu_items.is_daily）は戻すときのために残すので、アプリは読まず書かない。
*/

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

it('直すときに日替わりの枠の印を送られても、列を書き換えない', function (): void {
    $slot = MenuItem::factory()->daily()->create(['kitchen_id' => $this->kitchen->id, 'unit_price' => 700]);
    // 前の版の画面から送ったとき（印の欄が残っている）
    $input = ['name' => '日替わり A', 'unit_price' => '720', 'is_daily' => '1'];

    $this->put(route('kitchen.menu.update', ['menuItem' => $slot->id]), $input)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $slot->id]));

    $read = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->findOrFail($slot->id);

    expect($read->unit_price)->toBe(720)
        ->and($read->is_daily)->toBeTrue()
        ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);
});
