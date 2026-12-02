<?php

namespace App\Http\Middleware;

use App\Enums\ShopStatus;
use App\Services\Authorization\AuthorizationService;
use App\Services\Tenant\TenantContext;
use App\Services\Tenant\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantMiddleware
{
    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly TenantContext $context,
        private readonly AuthorizationService $authorization,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        $shop = $this->resolver->resolve($request);
        abort_unless($shop, 404, 'Shop context was not found.');
        abort_unless($this->authorization->isShopMember($user, $shop), 403);
        abort_if(
            in_array($shop->status, [ShopStatus::Suspended, ShopStatus::Inactive], true),
            403,
            'This shop is not currently available.',
        );

        $this->context->setCurrentShop($shop);

        return $next($request);
    }
}
