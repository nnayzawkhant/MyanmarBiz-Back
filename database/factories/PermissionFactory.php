<?php

namespace Database\Factories;

use App\Models\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    public function definition(): array
    {
        $slug = Str::slug(fake()->unique()->words(3, true), '.');

        return [
            'name' => $slug,
            'slug' => $slug,
            'module' => Str::before($slug, '.'),
            'description' => fake()->optional()->sentence(),
        ];
    }
}
