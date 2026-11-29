<?php

declare(strict_types=1);

use App\Models\SiteQr;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('token_hash は配列と JSON に出さない', function (): void {
    $qr = SiteQr::factory()->create();

    expect($qr->token_hash)->toBeString()
        ->and($qr->toArray())->not->toHaveKey('token_hash')
        ->and($qr->toJson())->not->toContain((string) $qr->token_hash);
});
