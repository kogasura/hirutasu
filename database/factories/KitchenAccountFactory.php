<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Support\StateWrites;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<KitchenAccount>
 */
class KitchenAccountFactory extends Factory
{
    /** 何度もハッシュを作らないように、1 度だけ作って使い回す */
    protected static ?string $password;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kitchen_id' => Kitchen::factory(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
            'owner_name' => '山田 太郎',
            'owner_phone' => '090-1234-5678',
            'remember_token' => Str::random(10),
            'consent_version' => '2026-12-01',
            'consent_at' => now(),
        ];
    }

    /**
     * 状態の列（StateWrites）を書く印を立てて保存する。テストの道具なので、決まった所の外でも作れるようにする。
     *
     * @param  Collection<int, KitchenAccount>  $results
     */
    protected function store(Collection $results): void
    {
        StateWrites::run(fn () => parent::store($results));
    }
}
