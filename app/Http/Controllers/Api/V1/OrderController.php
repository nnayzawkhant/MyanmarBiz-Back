<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Order\CancelOrderRequest;
use App\Http\Requests\Api\V1\Order\OrderListRequest;
use App\Http\Resources\Api\V1\Order\OrderManagementResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Models\Shop;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orderService) {}

    public function index(OrderListRequest $request): JsonResponse
    {
        Gate::authorize('customerOrder.viewAny');
        $orders = $this->orderService->paginateCustomerOrders(
            $request->user(),
            $this->currentShop($request),
            $request->validated(),
        );

        return ApiResponse::paginated(
            'Orders retrieved successfully.',
            $orders,
            static fn (Order $order): array => OrderManagementResource::make($order)->resolve($request),
        );
    }

    public function show(Request $request, int $order): JsonResponse
    {
        $order = $this->orderService->findCustomerOrderForShop(
            $request->user(),
            $this->currentShop($request),
            $order,
        );
        Gate::authorize('customerOrder.view', $order);

        return ApiResponse::success('Order retrieved successfully.', [
            'order' => OrderManagementResource::make($order)->resolve($request),
        ]);
    }

    public function cancel(CancelOrderRequest $request, int $order): JsonResponse
    {
        $order = $this->orderService->findCustomerOrderForShop(
            $request->user(),
            $this->currentShop($request),
            $order,
        );
        Gate::authorize('customerOrder.cancel', $order);
        $order = $this->orderService->cancelCustomerOrder(
            $order,
            $request->user(),
            $request->validated('reason'),
        );

        return ApiResponse::success('Order cancelled successfully.', [
            'order' => OrderManagementResource::make($order)->resolve($request),
        ]);
    }

    private function currentShop(Request $request): Shop
    {
        $resolution = $request->attributes->get('domain_resolution');
        $shop = is_array($resolution) ? ($resolution['shop'] ?? null) : null;

        if (! $shop instanceof Shop || $shop->status->value !== 'active') {
            throw new NotFoundHttpException('No active shop is configured for this host.');
        }

        return $shop;
    }
}
