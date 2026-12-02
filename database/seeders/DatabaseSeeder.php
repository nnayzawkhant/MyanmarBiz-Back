<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            AccessControlSeeder::class,
            PlatformOwnerSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call([
                LocalStorefrontSeeder::class,
                LocalBusinessDataSeeder::class,
                LocalScaleDataSeeder::class,
                LocalMultiShopSeeder::class,
            ]);
        }
    }
}
