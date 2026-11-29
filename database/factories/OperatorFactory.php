<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Operator;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * パスワードを決め終えた運営者。
 *
 * @extends Factory<Operator>
 */
class OperatorFactory extends Factory
{
    /** 何度もハッシュを作らないように、1 度だけ作って使い回す */
    protected static ?string $password;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
            'password_set_at' => now(),
            'remember_token' => Str::random(10),
            'display_name' => '運営 一郎',
        ];
    }
}
