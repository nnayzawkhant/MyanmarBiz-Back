<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantContext;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionFeature
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function handle(Request $request, Closure $next, string $kind, string $key): Response
    {
        $shop = $this->shop($request);
        abort_unless($shop, 404, 'Shop context was not found.');

        if ($kind === 'feature') {
            $this->subscriptions->assertFeature($shop, $key);
        } elseif ($kind === 'limit') {
            $this->subscriptions->assertLimit($shop, $key);
        } else {
            throw new \InvalidArgumentException('Unsupported subscription middleware check.');
        }

        return $next($request);
    }

    private function shop(Request $request): ?Shop
    {
        try {
            return $this->tenantContext->currentShop();
        } catch (LogicException) {
            $resolution = $request->attributes->get('domain_resolution');

            return is_array($resolution) ? ($resolution['shop'] ?? null) : null;
        }
    }
}
