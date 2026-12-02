<?php

namespace Database\Factories;

use App\Models\PosSession;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PosSession>
 */
class PosSessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory()->active(),
            'user_id' => User::factory(),
            'status' => 'open',
            'opening_cash' => fake()->randomFloat(2, 0, 100000),
            'opened_at' => now(),
        ];
    }
}
