<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// 運営者のホーム（GET /ops・設計書 §13-2・D-41）。

it('ログインしていないと /ops/login へ戻す', function (): void {
    $this->get('/ops')->assertRedirect('/ops/login');
});

it('運営者はホームを開ける', function (): void {
    $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops')
        ->assertOk()
        ->assertSee('<h1>ホーム</h1>', false)
        ->assertSee('<span class="shopname">運営</span>', false)
        // 下のナビは置かない（D-41）
        ->assertDontSee('class="tabbar"', false);
});

it('行き先の一覧に、店の一覧へのリンクがある', function (): void {
    $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops')
        ->assertOk()
        ->assertSee('<a href="'.route('ops.kitchens.index').'"><span class="grow"><span class="name">店</span>', false);
});

it('行き先は route があるものだけ出す', function (): void {
    $operator = Operator::factory()->create();
    $html = (string) $this->actingAs($operator, 'operator')->get('/ops')->assertOk()->getContent();

    // 今ある行き先の数だけリンクが出る
    $names = ['ops.kitchens.index', 'ops.sites.index', 'ops.orders.index', 'ops.operators.index', 'ops.legal.index', 'ops.payments.index'];
    $existing = array_values(array_filter($names, fn (string $name): bool => Route::has($name)));
    expect(substr_count($html, '<a href="'.url('/ops').'/'))->toBe(count($existing));

    // 後から route を足すと、その行き先が出る
    if (! Route::has('ops.sites.index')) {
        Route::middleware(['web', 'auth:operator'])->get('/ops/__test-sites', fn () => 'sites')->name('ops.sites.index');
        Route::getRoutes()->refreshNameLookups();

        $this->actingAs($operator, 'operator')
            ->get('/ops')
            ->assertOk()
            ->assertSee('<a href="'.url('/ops/__test-sites').'"><span class="grow"><span class="name">現場</span>', false);
    }
});

it('オーナーのログインでは入れない', function (): void {
    $this->actingAs(KitchenAccount::factory()->create(), 'kitchen')
        ->get('/ops')
        ->assertRedirect('/ops/login');
});
