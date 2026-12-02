<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\ShopDomain;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ShopDomain>
 */
class ShopDomainFactory extends Factory
{
    protected $model = ShopDomain::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'domain' => fake()->unique()->domainName(),
            'type' => 'custom',
            'is_primary' => false,
            'status' => 'pending',
            'verification_token' => Str::random(48),
        ];
    }

    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'active',
            'verified_at' => now(),
            'activated_at' => now(),
        ]);
    }
}
