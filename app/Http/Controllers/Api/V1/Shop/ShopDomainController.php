<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\ApproveShopDomainRequest;
use App\Http\Requests\Api\V1\Shop\CreateShopDomainRequest;
use App\Http\Requests\Api\V1\Shop\PlatformShopDomainListRequest;
use App\Http\Requests\Api\V1\Shop\ProvisionShopSubdomainRequest;
use App\Http\Requests\Api\V1\Shop\VerifyShopDomainRequest;
use App\Http\Resources\Api\V1\Shop\ShopDomainResource;
use App\Http\Resources\Api\V1\Shop\ShopResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop;
use App\Models\ShopDomain;
use App\Services\Domain\ShopDomainService;
use App\Services\Notification\BusinessNotificationService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ShopDomainController extends Controller
{
    public function __construct(
        private readonly ShopDomainService $domainService,
        private readonly TenantContext $tenantContext,
        private readonly BusinessNotificationService $notifications,
    ) {}

    public function index(): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('viewAny', [ShopDomain::class, $shop]);

        return ApiResponse::success('Shop domains retrieved successfully.', [
            'domains' => ShopDomainResource::collection($this->domainService->currentShopDomains())
                ->resolve(request()),
        ]);
    }

    public function store(CreateShopDomainRequest $request): JsonResponse
    {
        $shop = $this->tenantContext->currentShop();
        Gate::authorize('create', [ShopDomain::class, $shop]);
        $result = $this->domainService->submitCustomDomain($request->validated('domain'));

        return ApiResponse::success('Domain submitted for verification.', [
            'domain' => ShopDomainResource::make($result['domain'])->resolve($request),
            'verification' => [
                'record_type' => 'TXT',
                'record_name' => '_myanmarbiz-verification.'.$result['domain']->domain,
                'record_value' => 'myanmarbiz-verification='.$result['token'],
            ],
        ], status: 201);
    }

    public function verify(VerifyShopDomainRequest $request, ShopDomain $shopDomain): JsonResponse
    {
        Gate::authorize('verify', $shopDomain);
        $shop = $this->tenantContext->currentShop();
        abort_unless($shopDomain->shop_id === $shop->getKey(), 404);
        $domain = $this->domainService->verify($shopDomain, $request->validated('token'));

        return ApiResponse::success(
            $domain->status->value === 'verified'
                ? 'Domain ownership verified; awaiting platform approval.'
                : 'Domain verification record was not found.',
            ['domain' => ShopDomainResource::make($domain)->resolve($request)],
            status: $domain->status->value === 'verified' ? 200 : 202,
        );
    }

    public function platformIndex(PlatformShopDomainListRequest $request): JsonResponse
    {
        Gate::authorize('viewPlatformAny', ShopDomain::class);
        $filters = $request->validated();
        $domains = $this->domainService->platformDomains(
            $filters['status'] ?? null,
            (int) ($filters['per_page'] ?? 20),
            $filters['sort'] ?? '-created_at',
        );

        return ApiResponse::paginated(
            'Platform domains retrieved successfully.',
            $domains,
            static fn (ShopDomain $domain): array => [
                ...ShopDomainResource::make($domain)->resolve(request()),
                'shop' => ShopResource::make($domain->shop)->resolve(request()),
            ],
        );
    }

    public function provision(
        ProvisionShopSubdomainRequest $request,
        Shop $shop,
    ): JsonResponse {
        Gate::authorize('provision', [ShopDomain::class, $shop]);
        $domain = $this->domainService->provisionSubdomain(
            $shop,
            $request->validated('label'),
            (bool) $request->validated('is_primary', false),
        );

        return ApiResponse::success('Shop subdomain activated.', [
            'domain' => ShopDomainResource::make($domain)->resolve($request),
        ], status: 201);
    }

    public function approve(ApproveShopDomainRequest $request, ShopDomain $shopDomain): JsonResponse
    {
        Gate::authorize('approve', $shopDomain);
        $domain = $this->domainService->approve(
            $shopDomain,
            (bool) $request->validated('is_primary', false),
        );
        $shop = $domain->shop;
        $this->notifications->notifyShopTeam(
            $shop,
            'domain_approved',
            'Custom domain approved',
            "The domain {$domain->domain} has been approved.",
            roles: ['shop-owner'],
            url: '/api/v1/shop/domains',
            context: ['domain_id' => $domain->getKey(), 'domain' => $domain->domain],
        );

        return ApiResponse::success('Domain approved and activated.', [
            'domain' => ShopDomainResource::make($domain)->resolve($request),
        ]);
    }

    public function reject(ShopDomain $shopDomain): JsonResponse
    {
        Gate::authorize('reject', $shopDomain);
        $domain = $this->domainService->reject($shopDomain);
        $this->notifications->notifyShopTeam(
            $domain->shop,
            'domain_rejected',
            'Custom domain rejected',
            "The domain {$domain->domain} was rejected.",
            roles: ['shop-owner'],
            url: '/api/v1/shop/domains',
            context: ['domain_id' => $domain->getKey(), 'domain' => $domain->domain],
        );

        return ApiResponse::success('Domain rejected.', [
            'domain' => ShopDomainResource::make($domain)->resolve(request()),
        ]);
    }

    public function activate(ShopDomain $shopDomain): JsonResponse
    {
        Gate::authorize('approve', $shopDomain);
        $domain = $this->domainService->activate($shopDomain);

        return ApiResponse::success('Domain activated.', [
            'domain' => ShopDomainResource::make($domain)->resolve(request()),
        ]);
    }

    public function suspend(ShopDomain $shopDomain): JsonResponse
    {
        Gate::authorize('reject', $shopDomain);

        return ApiResponse::success('Domain suspended.', [
            'domain' => ShopDomainResource::make($this->domainService->suspend($shopDomain))->resolve(request()),
        ]);
    }
}
