<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use App\Services\Authorization\AuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        abort_unless(
            $this->authorization->hasPermission($user, $permission, $this->routeShop($request)),
            403,
        );

        return $next($request);
    }

    private function routeShop(Request $request): ?Shop
    {
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Shop) {
                return $parameter;
            }
        }

        return null;
    }
}
