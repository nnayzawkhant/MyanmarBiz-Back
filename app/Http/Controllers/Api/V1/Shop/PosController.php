<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\POS\CashMovementListRequest;
use App\Http\Requests\Api\V1\POS\CloseSessionRequest;
use App\Http\Requests\Api\V1\POS\CreateSaleRequest;
use App\Http\Requests\Api\V1\POS\OpenSessionRequest;
use App\Http\Requests\Api\V1\POS\RecordCashMovementRequest;
use App\Http\Requests\Api\V1\POS\RefundSaleRequest;
use App\Http\Requests\Api\V1\POS\SaleListRequest;
use App\Http\Requests\Api\V1\POS\SessionListRequest;
use App\Http\Resources\Api\V1\POS\PosCashMovementResource;
use App\Http\Resources\Api\V1\POS\PosSaleResource;
use App\Http\Resources\Api\V1\POS\PosSessionResource;
use App\Http\Responses\ApiResponse;
use App\Models\PosCashMovement;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Services\POS\PosService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PosController extends Controller
{
    public function __construct(
        private readonly PosService $posService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function openSession(OpenSessionRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.create', $shop);
        $session = $this->posService->openSession(
            $shop,
            $request->user(),
            $request->validated('opening_cash'),
        );

        return ApiResponse::success(
            'POS session opened successfully.',
            ['session' => PosSessionResource::make($session->load('cashier'))->resolve($request)],
            status: 201,
        );
    }

    public function currentSession(): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.view', $shop);
        $session = $this->posService->currentSession($shop, request()->user());

        return ApiResponse::success('Current POS session retrieved successfully.', [
            'session' => $session ? PosSessionResource::make($session)->resolve(request()) : null,
        ]);
    }

    public function sessions(SessionListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.view', $shop);
        $sessions = $this->posService->paginateSessions($shop, $request->validated());

        return ApiResponse::paginated(
            'POS sessions retrieved successfully.',
            $sessions,
            static fn (PosSession $session): array => PosSessionResource::make($session)->resolve($request),
        );
    }

    public function closeSession(CloseSessionRequest $request, int $session): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.close', $shop);
        $closed = $this->posService->closeSession(
            $shop,
            $session,
            $request->user(),
            $request->validated('actual_cash'),
        );

        return ApiResponse::success('POS session closed successfully.', [
            'session' => PosSessionResource::make($closed)->resolve($request),
        ]);
    }

    public function cashMovements(CashMovementListRequest $request, int $session): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.view', $shop);
        $movements = $this->posService->paginateCashMovements($shop, $session, $request->validated());

        return ApiResponse::paginated(
            'POS cash movements retrieved successfully.',
            $movements,
            static fn (PosCashMovement $movement): array => PosCashMovementResource::make($movement)->resolve($request),
        );
    }

    public function recordCashMovement(RecordCashMovementRequest $request, int $session): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.create', $shop);
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || mb_strlen($key) > 150) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['A non-empty idempotency key of at most 150 characters is required.'],
            ]);
        }

        $movement = $this->posService->recordCashMovement(
            $shop,
            $session,
            $request->user(),
            $request->validated(),
            $key,
        );

        return ApiResponse::success(
            'POS cash movement recorded successfully.',
            ['movement' => PosCashMovementResource::make($movement)->resolve($request)],
            status: 201,
        );
    }

    public function createSale(CreateSaleRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.create', $shop);
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || mb_strlen($key) > 150) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['A non-empty idempotency key of at most 150 characters is required.'],
            ]);
        }

        $sale = $this->posService->createSale(
            $shop,
            $request->user(),
            $request->validated(),
            $key,
        );

        return ApiResponse::success(
            'POS sale recorded successfully.',
            ['sale' => PosSaleResource::make($sale)->resolve($request)],
            status: 201,
        );
    }

    public function sales(SaleListRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('pos.view', $shop);
        $sales = $this->posService->paginateSales($shop, $request->validated());

        return ApiResponse::paginated(
            'POS sales retrieved successfully.',
            $sales,
            static fn (PosSale $sale): array => PosSaleResource::make($sale)->resolve($request),
        );
    }

    public function showSale(int $sale): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        $sale = $this->posService->findSale($shop, $sale);
        Gate::authorize('pos.view', $shop);

        return ApiResponse::success('POS sale retrieved successfully.', [
            'sale' => PosSaleResource::make($sale)->resolve(request()),
        ]);
    }

    public function refund(RefundSaleRequest $request, int $sale): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        $sale = $this->posService->findSale($shop, $sale);
        Gate::authorize('pos.refund', $shop);
        $sale = $this->posService->refund(
            $shop,
            $sale,
            $request->user(),
            $request->validated('reason'),
        );

        return ApiResponse::success('POS sale refunded successfully.', [
            'sale' => PosSaleResource::make($sale)->resolve($request),
        ]);
    }
}
