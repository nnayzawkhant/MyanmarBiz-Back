<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Shop>
 */
class ShopFactory extends Factory
{
    protected $model = Shop::class;

    public function definition(): array
    {
        $name = fake()->unique()->company();
        $slug = Str::slug($name).'-'.fake()->unique()->numerify('###');

        return [
            'name' => $name,
            'slug' => $slug,
            'code' => Str::upper(fake()->unique()->bothify('MB-#####')),
            'owner_id' => User::factory(),
            'status' => 'pending',
            'country' => 'Myanmar',
            'timezone' => 'Asia/Yangon',
            'currency' => 'MMK',
        ];
    }

    public function active(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'active']);
    }
}
