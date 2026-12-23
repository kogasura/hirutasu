<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Seller\AddressMode;
use App\Models\Seller;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * トライアル（M5）の版（屋号とメールだけ・D-32）。
 *
 * @extends Factory<Seller>
 */
class SellerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'legal_name' => null,
            'trade_name' => 'ひるたす',
            'supervisor_name' => null,
            'representative_name' => null,
            'address_mode' => AddressMode::OnRequest,
            'notice_address' => null,
            'notice_phone' => null,
            'email' => fake()->safeEmail(),
            'invoice_registration_no' => null,
            'stripe_account_id' => null,
            'valid_from' => now(),
        ];
    }
}
