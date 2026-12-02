<?php

namespace Database\Seeders;

use App\Enums\InventoryTransactionType;
use App\Enums\ShopMemberStatus;
use App\Enums\ShopStatus;
use App\Enums\UserStatus;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Models\ShopMember;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalMultiShopSeeder extends Seeder
{
    private const DEMO_PASSWORD = 'password';

    private const SHOPS = [
        [
            'slug' => 'fashion-demo-shop',
            'code' => 'DEMO-FASHION',
            'name' => 'Fashion Demo Shop',
            'host' => 'fashion-shop.localhost',
            'owner_name' => 'Fashion Demo Owner',
            'owner_email' => 'demo-owner-fashion@local.myanmarbiz.test',
            'categories' => ['Clothing', 'Accessories', 'Footwear'],
        ],
        [
            'slug' => 'grocery-demo-shop',
            'code' => 'DEMO-GROCERY',
            'name' => 'Grocery Demo Shop',
            'host' => 'grocery-shop.localhost',
            'owner_name' => 'Grocery Demo Owner',
            'owner_email' => 'demo-owner-grocery@local.myanmarbiz.test',
            'categories' => ['Groceries', 'Beverages', 'Household'],
        ],
        [
            'slug' => 'beauty-demo-shop',
            'code' => 'DEMO-BEAUTY',
            'name' => 'Beauty Demo Shop',
            'host' => 'beauty-shop.localhost',
            'owner_name' => 'Beauty Demo Owner',
            'owner_email' => 'demo-owner-beauty@local.myanmarbiz.test',
            'categories' => ['Skin Care', 'Hair Care', 'Personal Care'],
        ],
        [
            'slug' => 'tech-demo-shop',
            'code' => 'DEMO-TECH',
            'name' => 'Tech Demo Shop',
            'host' => 'tech-shop.localhost',
            'owner_name' => 'Tech Demo Owner',
            'owner_email' => 'demo-owner-tech@local.myanmarbiz.test',
            'categories' => ['Electronics', 'Accessories', 'Office Tech'],
        ],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The local multi-shop demo seeder can only run when APP_ENV=local.');
        }

        DB::transaction(function (): void {
            $demoShop = Shop::query()->where('slug', 'local-demo-shop')->firstOrFail();
            $this->seedDomain($demoShop, 'demo-shop.localhost', false);

            $plan = SubscriptionPlan::query()->where('slug', 'free')->firstOrFail();
            foreach (self::SHOPS as $shopIndex => $attributes) {
                $owner = User::query()->updateOrCreate(
                    ['email' => $attributes['owner_email']],
                    [
                        'name' => $attributes['owner_name'],
                        'password' => self::DEMO_PASSWORD,
                        'status' => UserStatus::Active,
                    ],
                );
                $shop = Shop::query()->updateOrCreate(
                    ['slug' => $attributes['slug']],
                    [
                        'name' => $attributes['name'],
                        'code' => $attributes['code'],
                        'owner_id' => $owner->getKey(),
                        'status' => ShopStatus::Active,
                        'description' => 'Local sample shop for testing multi-tenant storefronts.',
                        'country' => 'Myanmar',
                        'timezone' => 'Asia/Yangon',
                        'currency' => 'MMK',
                    ],
                );

                ShopMember::query()->updateOrCreate(
                    ['shop_id' => $shop->getKey(), 'user_id' => $owner->getKey()],
                    ['status' => ShopMemberStatus::Active, 'joined_at' => now()],
                );
                $role = Role::query()->where('slug', 'shop-owner')->firstOrFail();
                $owner->roleAssignments()->firstOrCreate([
                    'role_id' => $role->getKey(),
                    'shop_id' => $shop->getKey(),
                ]);

                Subscription::query()->firstOrCreate(
                    ['shop_id' => $shop->getKey(), 'subscription_plan_id' => $plan->getKey()],
                    [
                        'status' => 'active',
                        'starts_at' => now()->startOfMonth(),
                    ],
                );

                $this->seedDomain($shop, $attributes['host'], true);
                $this->seedCatalog($shop, $owner, $attributes['categories'], $shopIndex + 1);
            }
        });

        $this->command?->info(
            'Seeded five local demo shops. Use demo-shop.localhost, fashion-shop.localhost, '
            .'grocery-shop.localhost, beauty-shop.localhost, and tech-shop.localhost.',
        );
    }

    private function seedDomain(Shop $shop, string $host, bool $isPrimary): void
    {
        ShopDomain::query()->updateOrCreate(
            ['domain' => $host],
            [
                'shop_id' => $shop->getKey(),
                'type' => 'subdomain',
                'is_primary' => $isPrimary,
                'status' => 'active',
                'verified_at' => now(),
                'activated_at' => now(),
            ],
        );
    }

    /**
     * @param  list<string>  $categoryNames
     */
    private function seedCatalog(Shop $shop, User $owner, array $categoryNames, int $shopNumber): void
    {
        foreach ($categoryNames as $categoryIndex => $categoryName) {
            $category = Category::query()->updateOrCreate(
                [
                    'shop_id' => $shop->getKey(),
                    'slug' => sprintf('demo-category-%d-%d', $shopNumber, $categoryIndex + 1),
                ],
                [
                    'name' => $categoryName,
                    'description' => sprintf('Sample %s products for %s.', strtolower($categoryName), $shop->name),
                    'status' => 'active',
                    'sort_order' => $categoryIndex + 1,
                ],
            );

            for ($productNumber = 1; $productNumber <= 4; $productNumber++) {
                $catalogNumber = (($shopNumber - 1) * 12) + ($categoryIndex * 4) + $productNumber;
                $cost = 2500 + ($shopNumber * 500) + ($catalogNumber * 175);
                $price = $cost + 2000 + ($productNumber * 500);
                $product = Product::query()->updateOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'sku' => sprintf('SHOP-%02d-SKU-%03d', $shopNumber, $catalogNumber),
                    ],
                    [
                        'category_id' => $category->getKey(),
                        'name' => sprintf('%s Sample Item %02d', $categoryName, $productNumber),
                        'slug' => sprintf('shop-%02d-product-%02d', $shopNumber, $catalogNumber),
                        'barcode' => sprintf('8992000%06d', $catalogNumber),
                        'description' => sprintf('Sample item for the %s local storefront.', $shop->name),
                        'short_description' => sprintf('%s sample item.', $categoryName),
                        'cost_price' => number_format($cost, 2, '.', ''),
                        'selling_price' => number_format($price, 2, '.', ''),
                        'compare_price' => number_format($price + 1500, 2, '.', ''),
                        'status' => 'active',
                        'is_featured' => $productNumber === 1,
                        'track_inventory' => true,
                        'allow_backorder' => false,
                        'unit' => 'piece',
                    ],
                );

                $inventory = Inventory::query()->firstOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'product_id' => $product->getKey(),
                        'product_variant_id' => null,
                    ],
                    [
                        'quantity' => '30.000',
                        'reserved_quantity' => '0.000',
                        'reorder_level' => '5.000',
                    ],
                );

                $movement = InventoryTransaction::query()->firstOrCreate(
                    [
                        'shop_id' => $shop->getKey(),
                        'inventory_id' => $inventory->getKey(),
                        'type' => InventoryTransactionType::OpeningStock->value,
                        'reference_type' => 'local_multi_shop_seed',
                        'reference_id' => $product->getKey(),
                    ],
                    [
                        'product_id' => $product->getKey(),
                        'quantity_before' => '0.000',
                        'quantity_change' => '30.000',
                        'quantity_after' => '30.000',
                        'reserved_quantity_before' => '0.000',
                        'reserved_quantity_change' => '0.000',
                        'reserved_quantity_after' => '0.000',
                        'reason' => 'Opening stock for the local multi-shop demo catalog.',
                        'user_id' => $owner->getKey(),
                    ],
                );

                if ($movement->wasRecentlyCreated && (string) $inventory->quantity !== '30.000') {
                    $inventory->forceFill(['quantity' => '30.000'])->save();
                }
            }
        }
    }
}
