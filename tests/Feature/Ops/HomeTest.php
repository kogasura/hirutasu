<?php

declare(strict_types=1);

use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 運営者のホーム（GET /ops・設計書 §13-2・D-41）。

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
