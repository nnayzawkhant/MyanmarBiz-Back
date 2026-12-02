<?php

namespace Database\Factories;

use App\Models\PosCashMovement;
use App\Models\PosSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PosCashMovement>
 */
class PosCashMovementFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pos_session_id' => PosSession::factory(),
            'shop_id' => fn (array $attributes): int => (int) PosSession::query()
                ->whereKey($attributes['pos_session_id'])->value('shop_id'),
            'recorded_by' => User::factory(),
            'direction' => fake()->randomElement(['cash_in', 'cash_out']),
            'amount' => fake()->randomFloat(2, 0.01, 100000),
            'reason' => fake()->sentence(),
            'idempotency_hash' => hash('sha256', fake()->uuid()),
            'request_hash' => hash('sha256', fake()->uuid()),
            'recorded_at' => now(),
        ];
    }
}
