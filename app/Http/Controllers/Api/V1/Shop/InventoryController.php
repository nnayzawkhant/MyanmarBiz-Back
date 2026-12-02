<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Inventory\InventoryAdjustmentRequest;
use App\Http\Requests\Api\V1\Inventory\InventoryListRequest;
use App\Http\Requests\Api\V1\Inventory\InventoryTransactionListRequest;
use App\Http\Resources\Api\V1\Inventory\InventoryResource;
use App\Http\Resources\Api\V1\Inventory\InventoryTransactionResource;
use App\Http\Responses\ApiResponse;
use App\Models\Inventory;
use App\Services\Inventory\InventoryService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(InventoryListRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', [Inventory::class, $this->tenantContext->currentShop()]);
        $inventory = $this->inventoryService->paginateCurrentShop($request->validated());

        return ApiResponse::paginated(
            'Inventory retrieved successfully.',
            $inventory,
            static fn (Inventory $item): array => InventoryResource::make($item)->resolve($request),
        );
    }

    public function show(int $item): JsonResponse
    {
        $inventory = $this->inventoryService->findCurrentShopInventory($item);
        Gate::authorize('view', $inventory);

        return ApiResponse::success('Inventory item retrieved successfully.', [
            'item' => InventoryResource::make($inventory)->resolve(request()),
        ]);
    }

    public function adjust(InventoryAdjustmentRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('adjust', [Inventory::class, $shop]);
        $transaction = $this->inventoryService->adjustCurrentShop(
            $request->validated(),
            $request->user(),
        );

        return ApiResponse::success(
            'Inventory adjusted successfully.',
            ['transaction' => InventoryTransactionResource::make($transaction->load(['user', 'product', 'variant']))->resolve($request)],
            status: 201,
        );
    }

    public function transactions(InventoryTransactionListRequest $request): JsonResponse
    {
        Gate::authorize('viewTransactions', [Inventory::class, $this->tenantContext->currentShop()]);
        $transactions = $this->inventoryService->paginateCurrentShopTransactions($request->validated());

        return ApiResponse::paginated(
            'Inventory transactions retrieved successfully.',
            $transactions,
            static fn ($transaction): array => InventoryTransactionResource::make($transaction)->resolve($request),
        );
    }
}
