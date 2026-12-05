<?php

use App\Exceptions\SubscriptionFeatureUnavailableException;
use App\Http\Middleware\DomainMiddleware;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlatformOwner;
use App\Http\Middleware\EnsureShopMember;
use App\Http\Middleware\EnsureSubscriptionFeature;
use App\Http\Middleware\TenantMiddleware;
use App\Http\Responses\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('subscriptions:notify-lifecycle')->dailyAt('08:00')->withoutOverlapping();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'permission' => EnsurePermission::class,
            'shop.member' => EnsureShopMember::class,
            'tenant' => TenantMiddleware::class,
            'domain' => DomainMiddleware::class,
            'subscription' => EnsureSubscriptionFeature::class,
            'platform.owner' => EnsurePlatformOwner::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = match (true) {
                $exception instanceof ValidationException => $exception->status,
                $exception instanceof AuthenticationException => 401,
                $exception instanceof AuthorizationException => 403,
                $exception instanceof ModelNotFoundException => 404,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };

            $message = match (true) {
                $exception instanceof ValidationException => 'Validation failed.',
                $exception instanceof AuthenticationException => 'Unauthenticated.',
                $exception instanceof AuthorizationException => 'Forbidden.',
                $exception instanceof SubscriptionFeatureUnavailableException => $exception->getMessage(),
                $exception instanceof ModelNotFoundException, $status === 404 => 'Resource not found.',
                $exception instanceof HttpExceptionInterface => Response::$statusTexts[$status] ?? 'Request failed.',
                default => 'An unexpected error occurred.',
            };

            return ApiResponse::error(
                $message,
                $exception instanceof ValidationException ? $exception->errors() : [],
                $status,
            );
        });
    })->create();
