<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Inventory\InventoryService;
use App\Services\Notification\BusinessNotificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly BusinessNotificationService $notifications,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Order>
     */
    public function paginateCustomerOrders(User $user, Shop $shop, array $filters): LengthAwarePaginator
    {
        return $this->filtered(Order::query()
            ->forShop((int) $shop->getKey())
            ->whereHas('customer', fn (Builder $customer) => $customer->where('user_id', $user->getKey()))
            ->with(['items', 'statusHistories.actor']), $filters)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findCustomerOrder(User $user, int $orderId): Order
    {
        return Order::query()
            ->whereHas('customer', fn (Builder $customer) => $customer->where('user_id', $user->getKey()))
            ->with(['items', 'statusHistories.actor', 'shop'])
            ->findOrFail($orderId);
    }

    public function findCustomerOrderForShop(User $user, Shop $shop, int $orderId): Order
    {
        return Order::query()
            ->forShop((int) $shop->getKey())
            ->whereHas('customer', fn (Builder $customer) => $customer->where('user_id', $user->getKey()))
            ->with(['items', 'statusHistories.actor', 'shop'])
            ->findOrFail($orderId);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Order>
     */
    public function paginateShopOrders(Shop $shop, array $filters): LengthAwarePaginator
    {
        return $this->filtered(
            Order::query()->forShop((int) $shop->getKey())->with(['items', 'statusHistories.actor']),
            $filters,
        )->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findShopOrder(Shop $shop, int $orderId): Order
    {
        return Order::query()
            ->forShop((int) $shop->getKey())
            ->with(['items', 'statusHistories.actor', 'shop', 'payment'])
            ->findOrFail($orderId);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Order>
     */
    public function paginatePlatformOrders(array $filters): LengthAwarePaginator
    {
        $query = Order::query()->with(['items', 'statusHistories.actor', 'shop']);
        if (isset($filters['shop_id'])) {
            $query->where('shop_id', $filters['shop_id']);
        }

        return $this->filtered($query, $filters)
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findPlatformOrder(int $orderId): Order
    {
        return Order::query()
            ->with(['items', 'statusHistories.actor', 'shop'])
            ->findOrFail($orderId);
    }

    public function cancelCustomerOrder(Order $order, User $actor, ?string $note): Order
    {
        return $this->transition($order, OrderStatus::Cancelled, 'customer', $actor, $note);
    }

    public function updateShopStatus(Order $order, OrderStatus $status, User $actor, ?string $note): Order
    {
        return $this->transition($order, $status, 'shop', $actor, $note);
    }

    private function transition(
        Order $order,
        OrderStatus $to,
        string $source,
        User $actor,
        ?string $note,
    ): Order {
        return DB::transaction(function () use ($order, $to, $source, $actor, $note): Order {
            $payment = Payment::query()
                ->where('shop_id', $order->shop_id)
                ->where('order_id', $order->getKey())
                ->lockForUpdate()
                ->first();
            $lockedOrder = Order::query()
                ->where('shop_id', $order->shop_id)
                ->lockForUpdate()
                ->findOrFail($order->getKey());
            $from = $lockedOrder->status;

            if (! $this->canTransition($from, $to)) {
                throw ValidationException::withMessages([
                    'status' => ["An order cannot transition from {$from->value} to {$to->value}."],
                ]);
            }

            if ($to === OrderStatus::Confirmed
                && ($payment?->requires_proof === true
                    || in_array($lockedOrder->payment_method, ['bank_transfer', 'deposit_cod'], true))
                && (! $payment || ! in_array($payment->status, [PaymentStatus::Verified, PaymentStatus::Paid], true))) {
                throw ValidationException::withMessages([
                    'status' => ['Bank transfer proof must be verified before the order can be confirmed.'],
                ]);
            }

            if ($to === OrderStatus::Completed
                && in_array($lockedOrder->payment_method, ['cash_on_delivery', 'deposit_cod'], true)
                && $payment?->status !== PaymentStatus::Paid) {
                throw ValidationException::withMessages([
                    'status' => ['Cash on delivery must be collected before the order can be completed.'],
                ]);
            }

            if ($to === OrderStatus::Cancelled) {
                $this->releaseOrderReservations($lockedOrder, $actor);
            }

            $lockedOrder->status = $to;
            $lockedOrder->save();
            $this->audit->record(
                'order.status_updated',
                'orders',
                $lockedOrder,
                $actor,
                oldValues: ['status' => $from->value],
                newValues: ['status' => $to->value, 'source' => $source, 'note' => $note],
            );
            $lockedOrder->statusHistories()->create([
                'shop_id' => $lockedOrder->shop_id,
                'from_status' => $from,
                'to_status' => $to,
                'source' => $source,
                'note' => $note,
                'changed_by' => $actor->getKey(),
            ]);
            $customerUser = $lockedOrder->customer?->user;
            if ($customerUser) {
                $this->notifications->notifyUser(
                    $customerUser,
                    'order_status_changed',
                    'Order status updated',
                    "Order {$lockedOrder->order_number} is now {$to->value}.",
                    (int) $lockedOrder->shop_id,
                    '/api/v1/orders/'.$lockedOrder->getKey(),
                    [
                        'order_id' => $lockedOrder->getKey(),
                        'order_number' => $lockedOrder->order_number,
                        'from_status' => $from->value,
                        'to_status' => $to->value,
                    ],
                );
            }

            return $lockedOrder->refresh()->load(['items', 'statusHistories.actor', 'shop', 'payment']);
        });
    }

    private function releaseOrderReservations(Order $order, User $actor): void
    {
        $items = $order->items()
            ->with([
                'product' => fn ($query) => $query->withTrashed(),
                'variant' => fn ($query) => $query->withTrashed(),
            ])
            ->orderBy('product_id')
            ->orderBy('product_variant_id')
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            $product = $item->product;
            if (! $product) {
                continue;
            }
            $variant = $item->variant;
            $inventoryQuery = Inventory::query()
                ->where('shop_id', $order->shop_id)
                ->where('product_id', $item->product_id);
            $variant
                ? $inventoryQuery->where('product_variant_id', $variant->getKey())
                : $inventoryQuery->whereNull('product_variant_id');
            $inventory = $inventoryQuery->lockForUpdate()->first();
            if (! $inventory || $inventory->reserved_quantity === '0.000') {
                continue;
            }

            $this->inventoryService->releaseReservation(
                $product,
                $variant,
                (string) $item->quantity,
                'Storefront order '.$order->order_number.' cancelled.',
                'order',
                (int) $order->getKey(),
                $actor,
            );
        }
    }

    private function canTransition(OrderStatus $from, OrderStatus $to): bool
    {
        $transitions = [
            OrderStatus::Pending->value => [OrderStatus::Confirmed, OrderStatus::Cancelled],
            OrderStatus::Confirmed->value => [OrderStatus::Processing, OrderStatus::Cancelled],
            OrderStatus::Processing->value => [OrderStatus::ReadyToShip, OrderStatus::Cancelled],
            OrderStatus::ReadyToShip->value => [OrderStatus::Shipping, OrderStatus::Cancelled],
            OrderStatus::Shipping->value => [OrderStatus::Delivered],
            OrderStatus::Delivered->value => [OrderStatus::Completed, OrderStatus::Returned],
            OrderStatus::Completed->value => [OrderStatus::Returned],
            OrderStatus::Returned->value => [OrderStatus::Refunded],
            OrderStatus::Cancelled->value => [],
            OrderStatus::Refunded->value => [],
        ];

        return in_array($to, $transitions[$from->value], true);
    }

    /**
     * @param  Builder<Order>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    private function filtered(Builder $query, array $filters): Builder
    {
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['shop_id'])) {
            $query->where('shop_id', $filters['shop_id']);
        }
        if (isset($filters['search'])) {
            $query->where('order_number', 'like', '%'.$filters['search'].'%');
        }

        $sort = $filters['sort'] ?? '-placed_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');
        $allowed = ['placed_at', 'created_at', 'order_number', 'status', 'total'];

        return $query->orderBy(in_array($column, $allowed, true) ? $column : 'placed_at', $direction)
            ->orderBy('id', $direction);
    }
}
