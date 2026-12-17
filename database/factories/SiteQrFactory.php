<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Kitchen;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Ops\ReceiptCodes;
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
            'receipt_code' => fn (array $attributes): string => ReceiptCodes::nextFor((int) $attributes['site_id'], (int) $attributes['kitchen_id']),
            // テストの値。形（hex 64 文字）だけ Tokens::hash に合わせる。鍵を付けないので、トークンでは引けない
            'token_hash' => hash('sha256', Tokens::generate()),
            'issued_at' => now(),
        ];
    }
}
