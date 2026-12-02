<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class AccessControlSeeder extends Seeder
{
    private const PERMISSIONS = [
        'platform.dashboard.view',
        'platform.shops.view',
        'platform.shops.create',
        'platform.shops.update',
        'platform.shops.delete',
        'platform.domains.manage',
        'platform.users.view',
        'platform.roles.manage',
        'platform.settings.manage',
        'platform.products.moderate',
        'platform.plans.manage',
        'platform.subscriptions.manage',
        'platform.audit-logs.view',
        'shop.dashboard.view',
        'shop.products.view',
        'shop.products.create',
        'shop.products.update',
        'shop.products.delete',
        'shop.categories.view',
        'shop.categories.manage',
        'inventory.view',
        'inventory.adjust',
        'inventory.transfer',
        'pos.view',
        'pos.create',
        'pos.refund',
        'pos.close',
        'orders.view',
        'orders.create',
        'orders.update',
        'orders.cancel',
        'payments.view',
        'payments.verify',
        'customers.view',
        'customers.manage',
        'discounts.manage',
        'reports.view',
        'reports.export',
        'staff.view',
        'staff.manage',
        'expenses.manage',
        'bundles.view',
        'bundles.manage',
        'shop.settings.view',
        'shop.settings.update',
        'shop.domains.manage',
        'shop.subscriptions.view',
        'shop.audit-logs.view',
        'storefront.products.view',
        'storefront.categories.view',
        'customer.profile.view',
        'customer.profile.update',
        'customer.orders.view',
        'customer.orders.create',
        'customer.orders.cancel',
        'customer.cart.manage',
        'customer.reviews.manage',
    ];

    public function run(): void
    {
        $permissions = [];
        foreach (self::PERMISSIONS as $slug) {
            $module = Str::contains($slug, '.')
                ? Str::beforeLast($slug, '.')
                : Str::before($slug, '.');
            $permissions[$slug] = Permission::updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $slug,
                    'module' => $module,
                    'description' => Str::of($slug)->replace('.', ' ')->title()->toString(),
                ],
            );
        }

        $platformOwner = $this->role('Platform Owner', 'platform-owner');
        $shopOwner = $this->role('Shop Owner', 'shop-owner');
        $shopManager = $this->role('Shop Manager', 'shop-manager');
        $cashier = $this->role('Cashier', 'cashier');
        $staff = $this->role('Staff', 'staff');
        $customer = $this->role('Customer', 'customer');

        $platformOwner->permissions()->sync(array_map(
            static fn (Permission $permission) => $permission->id,
            array_filter($permissions, static fn (Permission $permission) => str_starts_with($permission->slug, 'platform.')),
        ));

        $shopPermissions = array_filter(
            $permissions,
            static fn (Permission $permission) => ! str_starts_with($permission->slug, 'platform.')
                && ! str_starts_with($permission->slug, 'customer.')
                && ! str_starts_with($permission->slug, 'storefront.'),
        );
        $shopOwner->permissions()->sync($this->ids($shopPermissions));

        $shopManager->permissions()->sync($this->ids($this->select($permissions, [
            'shop.dashboard.view', 'shop.products.view', 'shop.products.create', 'shop.products.update',
            'shop.audit-logs.view',
            'shop.categories.view', 'shop.categories.manage',
            'inventory.view', 'inventory.adjust', 'inventory.transfer',
            'pos.view', 'pos.create', 'pos.refund', 'pos.close',
            'orders.view', 'orders.create', 'orders.update', 'orders.cancel',
            'payments.view', 'payments.verify',
            'customers.view', 'customers.manage',
            'reports.view', 'reports.export', 'staff.view', 'staff.manage',
            'expenses.manage',
            'bundles.view', 'bundles.manage',
        ])));

        $cashier->permissions()->sync($this->ids($this->select($permissions, [
            'shop.dashboard.view', 'shop.products.view', 'shop.categories.view',
            'inventory.view', 'pos.view', 'pos.create',
            'orders.view', 'orders.create', 'orders.update', 'customers.view',
            'payments.view',
        ])));

        $staff->permissions()->sync($this->ids($this->select($permissions, [
            'shop.dashboard.view', 'shop.products.view', 'shop.categories.view',
            'inventory.view', 'orders.view',
        ])));

        $customer->permissions()->sync($this->ids($this->select($permissions, [
            'storefront.products.view', 'storefront.categories.view',
            'customer.profile.view', 'customer.profile.update',
            'customer.orders.view', 'customer.orders.create',
            'customer.orders.cancel',
            'customer.cart.manage', 'customer.reviews.manage',
        ])));
    }

    private function role(string $name, string $slug): Role
    {
        return Role::updateOrCreate(
            ['slug' => $slug],
            ['name' => $name],
        );
    }

    /**
     * @param  array<string, Permission>  $permissions
     * @param  list<string>  $slugs
     * @return array<string, Permission>
     */
    private function select(array $permissions, array $slugs): array
    {
        return array_intersect_key($permissions, array_flip($slugs));
    }

    /**
     * @param  array<string, Permission>  $permissions
     * @return list<int>
     */
    private function ids(array $permissions): array
    {
        return array_values(array_map(
            static fn (Permission $permission) => $permission->id,
            $permissions,
        ));
    }
}
