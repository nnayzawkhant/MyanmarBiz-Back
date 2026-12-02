<?php

namespace Database\Seeders;

use App\Enums\ShopMemberStatus;
use App\Enums\ShopStatus;
use App\Enums\UserStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalStorefrontSeeder extends Seeder
{
    private const DEMO_PASSWORD = 'password';

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The local storefront demo seeder can only run when APP_ENV=local.');
        }

        DB::transaction(function (): void {
            $platformOwner = $this->demoUser(
                'Local Demo Platform Owner',
                'demo-platform-owner@local.myanmarbiz.test',
            );
            $this->assignRole($platformOwner, 'platform-owner');

            $owner = $this->demoUser(
                'Local Demo Shop Owner',
                'demo-owner@local.myanmarbiz.test',
            );

            $shop = Shop::withTrashed()->firstOrNew(['slug' => 'local-demo-shop']);
            $shop->fill([
                'name' => 'Local Demo Shop',
                'code' => 'LOCAL-DEMO',
                'owner_id' => $owner->getKey(),
                'status' => ShopStatus::Active,
                'description' => 'Sample storefront content for local development.',
                'country' => 'Myanmar',
                'timezone' => 'Asia/Yangon',
                'currency' => 'MMK',
            ]);
            if ($shop->trashed()) {
                $shop->restore();
            } else {
                $shop->save();
            }

            ShopMember::query()->updateOrCreate(
                ['shop_id' => $shop->getKey(), 'user_id' => $owner->getKey()],
                ['status' => ShopMemberStatus::Active, 'joined_at' => now()],
            );
            $this->assignRole($owner, 'shop-owner', $shop->getKey());

            $customer = $this->demoUser(
                'Local Demo Customer',
                'demo-customer@local.myanmarbiz.test',
            );
            $customer->customerProfile()->firstOrCreate();
            $this->assignRole($customer, 'customer');

            $categories = [
                'accessories' => Category::query()->updateOrCreate(
                    ['shop_id' => $shop->getKey(), 'slug' => 'accessories'],
                    ['name' => 'Accessories', 'description' => 'Everyday carry and personal accessories.', 'status' => 'active', 'sort_order' => 1],
                ),
                'home-goods' => Category::query()->updateOrCreate(
                    ['shop_id' => $shop->getKey(), 'slug' => 'home-goods'],
                    ['name' => 'Home Goods', 'description' => 'Useful items for home and desk.', 'status' => 'active', 'sort_order' => 2],
                ),
            ];

            $products = [
                [
                    'category_id' => $categories['accessories']->getKey(),
                    'name' => 'Cotton Tote Bag',
                    'slug' => 'cotton-tote-bag',
                    'sku' => 'DEMO-TOTE-001',
                    'short_description' => 'A lightweight reusable cotton tote.',
                    'description' => 'A simple reusable tote bag for everyday errands.',
                    'selling_price' => '12000.00',
                    'compare_price' => '15000.00',
                    'is_featured' => true,
                ],
                [
                    'category_id' => $categories['accessories']->getKey(),
                    'name' => 'Woven Everyday Scarf',
                    'slug' => 'woven-everyday-scarf',
                    'sku' => 'DEMO-SCARF-001',
                    'short_description' => 'A soft woven scarf for everyday wear.',
                    'description' => 'A versatile woven scarf available from the local demo catalog.',
                    'selling_price' => '18000.00',
                    'compare_price' => null,
                    'is_featured' => true,
                ],
                [
                    'category_id' => $categories['home-goods']->getKey(),
                    'name' => 'Ceramic Coffee Mug',
                    'slug' => 'ceramic-coffee-mug',
                    'sku' => 'DEMO-MUG-001',
                    'short_description' => 'A ceramic mug for coffee, tea, or the desk.',
                    'description' => 'A reusable ceramic mug in a clean, simple style.',
                    'selling_price' => '9500.00',
                    'compare_price' => null,
                    'is_featured' => true,
                ],
                [
                    'category_id' => $categories['home-goods']->getKey(),
                    'name' => 'Desk Organizer Tray',
                    'slug' => 'desk-organizer-tray',
                    'sku' => 'DEMO-TRAY-001',
                    'short_description' => 'A compact tray to keep small desk items together.',
                    'description' => 'A simple organizer tray for keys, stationery, and other small items.',
                    'selling_price' => '14500.00',
                    'compare_price' => null,
                    'is_featured' => false,
                ],
            ];

            foreach ($products as $attributes) {
                Product::query()->updateOrCreate(
                    ['shop_id' => $shop->getKey(), 'slug' => $attributes['slug']],
                    [
                        ...$attributes,
                        'cost_price' => '0.00',
                        'status' => 'active',
                        'track_inventory' => false,
                        'allow_backorder' => false,
                        'unit' => 'piece',
                    ],
                );
            }
        });

        $this->command?->info(
            'Local demo storefront seeded. Demo accounts: demo-platform-owner@local.myanmarbiz.test, '
            .'demo-owner@local.myanmarbiz.test, and demo-customer@local.myanmarbiz.test (password: password).',
        );
    }

    private function demoUser(string $name, string $email): User
    {
        return User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => self::DEMO_PASSWORD,
                'status' => UserStatus::Active,
            ],
        );
    }

    private function assignRole(User $user, string $roleSlug, ?int $shopId = null): void
    {
        $role = Role::query()->where('slug', $roleSlug)->firstOrFail();

        $user->roleAssignments()->firstOrCreate([
            'role_id' => $role->getKey(),
            'shop_id' => $shopId,
        ]);
    }
}
