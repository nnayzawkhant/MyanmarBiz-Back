<?php

namespace App\Http\Middleware;

use App\Services\Domain\DomainResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DomainMiddleware
{
    public function __construct(private readonly DomainResolver $resolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('domain_resolution', $this->resolver->resolve($request));

        return $next($request);
    }
}
