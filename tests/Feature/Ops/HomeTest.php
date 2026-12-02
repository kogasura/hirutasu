<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// 運営者のホーム（GET /ops・設計書 §13-2・D-41）。

it('ログインしていないと /ops/login へ戻す', function (): void {
    $this->get('/ops')->assertRedirect('/ops/login');
});

it('運営者はホームを開け、行き先の一覧に店の一覧へのリンクがある', function (): void {
    $this->actingAs(Operator::factory()->create(), 'operator')
        ->get('/ops')
        ->assertOk()
        ->assertSee('<h1>ホーム</h1>', false)
        ->assertSee('<span class="shopname">運営</span>', false)
        // 下のナビは置かない（D-41）
        ->assertDontSee('class="tabbar"', false)
        ->assertSee('<a href="'.route('ops.kitchens.index').'"><span class="grow"><span class="name">店</span>', false);
});

/**
 * ホームの「行き先」の nav の中の HTML。
 */
function opsHomeDestinations(string $html): string
{
    expect(preg_match('#<nav aria-label="行き先">(.*?)</nav>#s', $html, $matches))->toBe(1);

    return $matches[1];
}

it('行き先は route があるものだけ出す', function (): void {
    $operator = Operator::factory()->create();
    $nav = opsHomeDestinations((string) $this->actingAs($operator, 'operator')->get('/ops')->assertOk()->getContent());

    // 今ある行き先の数だけリンクが出る
    $names = ['ops.kitchens.index', 'ops.sites.index', 'ops.orders.index', 'ops.operators.index', 'ops.legal.index', 'ops.payments.index'];
    $existing = array_values(array_filter($names, fn (string $name): bool => Route::has($name)));
    expect(substr_count($nav, '<a href="'))->toBe(count($existing));

    // 注文の route はまだ無いので出ない（M4 で足す）。後から route を足すと出る
    expect(Route::has('ops.orders.index'))->toBeFalse()
        ->and($nav)->not->toContain('注文');

    Route::middleware(['web', 'auth:operator'])->get('/ops/__test-orders', fn () => 'orders')->name('ops.orders.index');
    Route::getRoutes()->refreshNameLookups();

    $nav = opsHomeDestinations((string) $this->actingAs($operator, 'operator')->get('/ops')->assertOk()->getContent());
    expect($nav)->toContain('<a href="'.url('/ops/__test-orders').'"><span class="grow"><span class="name">注文</span>')
        ->and(substr_count($nav, '<a href="'))->toBe(count($existing) + 1);
});

it('オーナーのログインでは入れない', function (): void {
    $this->actingAs(KitchenAccount::factory()->create(), 'kitchen')
        ->get('/ops')
        ->assertRedirect('/ops/login');
});

it('いちばん下に、ログアウトの form を出す', function (): void {
    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')->get('/ops')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $form = $dom->querySelector('form[action="'.route('ops.logout').'"]');

    expect($form)->not->toBeNull()
        ->and(trim((string) $form?->querySelector('button[type="submit"]')?->textContent))->toContain('ログアウト')
        // 行き先の一覧の後
        ->and($form?->previousElementSibling?->getAttribute('aria-label'))->toBe('行き先');
});

it('ログアウトの form は POST で送り、CSRF の印を付ける', function (): void {
    $html = (string) $this->actingAs(Operator::factory()->create(), 'operator')->get('/ops')->assertOk()->getContent();
    $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[action="'.route('ops.logout').'"]');

    expect(strtoupper((string) $form?->getAttribute('method')))->toBe('POST')
        ->and($form?->querySelector('input[type="hidden"][name="_token"]')?->getAttribute('value'))->toBe(session()->token());
});
