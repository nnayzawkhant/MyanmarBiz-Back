<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Order\OrderListRequest;
use App\Http\Requests\Api\V1\Order\UpdateOrderStatusRequest;
use App\Http\Resources\Api\V1\Order\OrderManagementResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Services\Order\OrderService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(OrderListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('shopOrder.viewAny', $shop);
        $orders = $this->orderService->paginateShopOrders($shop, $request->validated());

        return ApiResponse::paginated(
            'Shop orders retrieved successfully.',
            $orders,
            static fn (Order $order): array => OrderManagementResource::make($order)->resolve($request),
        );
    }

    public function show(int $order): JsonResponse
    {
        $order = $this->orderService->findShopOrder($this->tenantContext->currentShop(), $order);
        Gate::authorize('shopOrder.view', $order);

        return ApiResponse::success('Order retrieved successfully.', [
            'order' => OrderManagementResource::make($order)->resolve(request()),
        ]);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, int $order): JsonResponse
    {
        $order = $this->orderService->findShopOrder($this->tenantContext->currentShop(), $order);
        Gate::authorize('shopOrder.updateStatus', $order);
        $order = $this->orderService->updateShopStatus(
            $order,
            OrderStatus::from($request->validated('status')),
            $request->user(),
            $request->validated('note'),
        );

        return ApiResponse::success('Order status updated successfully.', [
            'order' => OrderManagementResource::make($order)->resolve($request),
        ]);
    }
}
