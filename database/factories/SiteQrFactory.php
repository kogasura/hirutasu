<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Kitchen;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 発行した QR。
 *
 * @extends Factory<SiteQr>
 */
class SiteQrFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'kitchen_id' => Kitchen::factory(),
            // テストの値。鍵付きのハッシュ（Tokens::hash）と同じ hex 64 文字の形
            'token_hash' => hash('sha256', Tokens::generate()),
            'issued_at' => now(),
        ];
    }
}
