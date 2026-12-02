<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Expense;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopCustomer;
use App\Models\ShopDomain;
use App\Models\StoredFile;
use App\Models\User;
use App\Policies\AuditLogPolicy;
use App\Policies\CategoryPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\DiscountPolicy;
use App\Policies\ExpensePolicy;
use App\Policies\InventoryPolicy;
use App\Policies\OrderPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PosPolicy;
use App\Policies\ProductPolicy;
use App\Policies\ProductVariantPolicy;
use App\Policies\ShopDomainPolicy;
use App\Policies\ShopPolicy;
use App\Policies\StoredFilePolicy;
use App\Services\Authorization\AuthorizationService;
use App\Services\Domain\DnsTxtDomainProofChecker;
use App\Services\Domain\DomainProofChecker;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->bind(DomainProofChecker::class, DnsTxtDomainProofChecker::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Shop::class, ShopPolicy::class);
        Gate::policy(ShopCustomer::class, CustomerPolicy::class);
        Gate::policy(ShopDomain::class, ShopDomainPolicy::class);
        Gate::policy(StoredFile::class, StoredFilePolicy::class);
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(ProductVariant::class, ProductVariantPolicy::class);
        Gate::policy(Inventory::class, InventoryPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);

        foreach ([
            'shop.products.view' => [ProductPolicy::class, 'view'],
            'shop.products.create' => [ProductPolicy::class, 'create'],
            'shop.products.update' => [ProductPolicy::class, 'update'],
            'shop.products.delete' => [ProductPolicy::class, 'delete'],
            'orders.view' => [OrderPolicy::class, 'view'],
            'orders.create' => [OrderPolicy::class, 'create'],
            'orders.update' => [OrderPolicy::class, 'update'],
            'orders.cancel' => [OrderPolicy::class, 'cancel'],
            'customers.view' => [CustomerPolicy::class, 'viewAny'],
            'customers.manage' => [CustomerPolicy::class, 'create'],
            'discount.manage' => [DiscountPolicy::class, 'manage'],
            'expenses.manage' => [ExpensePolicy::class, 'manage'],
            'pos.view' => [PosPolicy::class, 'view'],
            'pos.create' => [PosPolicy::class, 'create'],
            'pos.refund' => [PosPolicy::class, 'refund'],
            'pos.close' => [PosPolicy::class, 'close'],
        ] as $permission => $policyMethod) {
            [$policyClass, $method] = $policyMethod;
            Gate::define(
                $permission,
                fn (User $user, Shop $shop): bool => app($policyClass)->{$method}($user, $shop),
            );
        }

        Gate::define('customerOrder.viewAny', fn (User $user): bool => app(OrderPolicy::class)->customerViewAny($user));
        Gate::define('customerOrder.view', fn (User $user, Order $order): bool => app(OrderPolicy::class)->customerView($user, $order));
        Gate::define('customerOrder.cancel', fn (User $user, Order $order): bool => app(OrderPolicy::class)->customerCancel($user, $order));
        Gate::define('shopOrder.viewAny', fn (User $user, Shop $shop): bool => app(OrderPolicy::class)->shopViewAny($user, $shop));
        Gate::define('shopOrder.view', fn (User $user, Order $order): bool => app(OrderPolicy::class)->shopView($user, $order));
        Gate::define('shopOrder.updateStatus', fn (User $user, Order $order): bool => app(OrderPolicy::class)->shopUpdateStatus($user, $order));
        Gate::define('platformOrder.viewAny', fn (User $user): bool => app(OrderPolicy::class)->platformViewAny($user));
        Gate::define('platformOrder.view', fn (User $user, Order $order): bool => app(OrderPolicy::class)->platformView($user, $order));
        Gate::define('payment.viewAny', fn (User $user): bool => app(PaymentPolicy::class)->viewAny($user));
        Gate::define('payment.view', fn (User $user, Payment $payment): bool => app(PaymentPolicy::class)->view($user, $payment));
        Gate::define('payment.submitProof', fn (User $user, Payment $payment): bool => app(PaymentPolicy::class)->submitProof($user, $payment));
        Gate::define('payment.submitProofForOrder', fn (User $user, Order $order): bool => app(PaymentPolicy::class)->submitProofForOrder($user, $order));
        Gate::define('payment.shopViewProof', fn (User $user, Payment $payment): bool => app(PaymentPolicy::class)->shopViewProof($user, $payment));
        Gate::define('payment.shopView', fn (User $user, Payment $payment): bool => app(PaymentPolicy::class)->shopView($user, $payment));
        Gate::define('payment.verify', fn (User $user, Payment $payment): bool => app(PaymentPolicy::class)->verify($user, $payment));
        Gate::define(
            'reports.view',
            fn (User $user, Shop $shop): bool => app(AuthorizationService::class)
                ->isShopMember($user, $shop) && $user->hasPermission('reports.view', $shop),
        );
        Gate::define(
            'bundles.manage',
            fn (User $user, Shop $shop): bool => app(AuthorizationService::class)
                ->isShopMember($user, $shop) && $user->hasPermission('bundles.manage', $shop),
        );
        Gate::define(
            'shopStaff.view',
            fn (User $user, Shop $shop): bool => app(AuthorizationService::class)->isShopMember($user, $shop)
                && ($user->hasPermission('staff.view', $shop) || $user->hasPermission('staff.manage', $shop)),
        );
        Gate::define(
            'shopStaff.manage',
            fn (User $user, Shop $shop): bool => app(AuthorizationService::class)->isShopMember($user, $shop)
                && $user->hasPermission('staff.manage', $shop),
        );
        Gate::define(
            'shopAuditLogs.view',
            fn (User $user, Shop $shop): bool => app(AuditLogPolicy::class)
                ->viewAuditLogs($user, $shop),
        );
    }
}
