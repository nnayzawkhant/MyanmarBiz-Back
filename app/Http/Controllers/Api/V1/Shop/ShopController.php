<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\CreateShopRequest;
use App\Http\Requests\Api\V1\Shop\PlatformShopListRequest;
use App\Http\Requests\Api\V1\Shop\UpdateShopRequest;
use App\Http\Requests\Api\V1\Shop\UpdateShopSettingsRequest;
use App\Http\Resources\Api\V1\Shop\ShopResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Services\Shop\ShopService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ShopController extends Controller
{
    public function __construct(
        private readonly ShopService $shopService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(PlatformShopListRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Shop::class);
        $shops = $this->shopService->paginatePlatformShops($request->validated());

        return ApiResponse::paginated(
            'Shops retrieved successfully.',
            $shops,
            static fn (Shop $shop): array => ShopResource::make($shop)->resolve(request()),
        );
    }

    public function store(CreateShopRequest $request): JsonResponse
    {
        Gate::authorize('create', Shop::class);
        $shop = $this->shopService->createPlatformShop($request->validated());

        return ApiResponse::success(
            'Shop created successfully.',
            ['shop' => ShopResource::make($shop)->resolve($request)],
            status: 201,
        );
    }

    public function show(Shop $shop): JsonResponse
    {
        Gate::authorize('view', $shop);

        return ApiResponse::success('Shop retrieved successfully.', [
            'shop' => ShopResource::make($shop)->resolve(request()),
        ]);
    }

    public function update(UpdateShopRequest $request, Shop $shop): JsonResponse
    {
        Gate::authorize('update', $shop);
        $shop = $this->shopService->updatePlatformShop($shop, $request->validated());

        return ApiResponse::success('Shop updated successfully.', [
            'shop' => ShopResource::make($shop)->resolve($request),
        ]);
    }

    public function destroy(Shop $shop): JsonResponse
    {
        Gate::authorize('delete', $shop);
        $this->shopService->deletePlatformShop($shop);

        return ApiResponse::success('Shop deactivated successfully.');
    }

    public function activate(Shop $shop): JsonResponse
    {
        Gate::authorize('update', $shop);
        $shop = $this->shopService->setPlatformShopStatus($shop, ShopStatus::Active);

        return ApiResponse::success('Shop activated successfully.', [
            'shop' => ShopResource::make($shop)->resolve(request()),
        ]);
    }

    public function suspend(Shop $shop): JsonResponse
    {
        Gate::authorize('update', $shop);
        $shop = $this->shopService->setPlatformShopStatus($shop, ShopStatus::Suspended);

        return ApiResponse::success('Shop suspended successfully.', [
            'shop' => ShopResource::make($shop)->resolve(request()),
        ]);
    }

    public function current(): JsonResponse
    {
        $shop = $this->tenantContext->currentShop()->loadMissing('logo');
        Gate::authorize('view', $shop);
        $assignments = request()->user()
            ->roleAssignments()
            ->where('shop_id', $shop->getKey())
            ->with('role.permissions')
            ->get();
        $roles = $assignments
            ->pluck('role.slug')
            ->filter()
            ->unique()
            ->values();
        $permissions = $assignments
            ->flatMap(static fn ($assignment) => $assignment->role->permissions->pluck('slug'))
            ->unique()
            ->values();

        return ApiResponse::success('Current shop retrieved successfully.', [
            'shop' => ShopResource::make($shop)->resolve(request()),
            'roles' => $roles,
            'permissions' => $permissions,
        ]);
    }

    public function updateCurrent(UpdateShopRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('update', $shop);
        $shop = $this->shopService->updateCurrentShop($request->validated())->load('logo');

        return ApiResponse::success('Shop updated successfully.', [
            'shop' => ShopResource::make($shop)->resolve($request),
        ]);
    }

    public function settings(): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('viewSettings', $shop);

        return ApiResponse::success('Shop settings retrieved successfully.', [
            'settings' => $this->shopService->currentSettings(),
        ]);
    }

    public function updateSettings(UpdateShopSettingsRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('updateSettings', $shop);

        return ApiResponse::success('Shop settings updated successfully.', [
            'settings' => $this->shopService->updateCurrentSettings($request->validated('settings')),
        ]);
    }
}
