<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use App\Services\Authorization\AuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureShopMember
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        $shop = null;
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Shop) {
                $shop = $parameter;
                break;
            }
        }

        abort_unless($shop && $this->authorization->isShopMember($user, $shop), 403);

        return $next($request);
    }
}
