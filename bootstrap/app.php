<?php

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust proxies only where a hosting proxy actually sits in
        // front of the app (Render sets RENDER_EXTERNAL_URL; or set
        // TRUSTED_PROXIES explicitly). Locally nothing is trusted, so
        // forwarded headers cannot be spoofed in development.
        $trustedProxies = env('TRUSTED_PROXIES', env('RENDER_EXTERNAL_URL') ? '*' : null);
        if ($trustedProxies) {
            $middleware->trustProxies(at: $trustedProxies === '*' ? '*' : array_map('trim', explode(',', $trustedProxies)));
        }
        $middleware->api(prepend: [SetLocale::class]);
        $middleware->alias([
            'role' => EnsureRole::class,
            'permission' => EnsurePermission::class,
            'account.active' => EnsureAccountActive::class,
            'idempotent' => EnsureIdempotency::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every 403 the API returns is written to the activity log as a
        // security event (security.forbidden) — role denials, suspended-
        // account blocks, and branch-scope denials from the use cases.
        // A renderable (not a reportable) is used because 403 exceptions
        // are on the framework's dont-report list; returning null lets
        // the default rendering continue untouched.
        $logForbidden = function (Request $request): void {
            try {
                app(ActivityLogger::class)->log(
                    $request->user(),
                    'security.forbidden',
                    null,
                    [],
                    ['method' => $request->method(), 'path' => $request->path()],
                );
            } catch (Throwable) {
                // Logging must never break error rendering.
            }
        };

        $exceptions->renderable(function (AuthorizationException $e, Request $request) use ($logForbidden) {
            $logForbidden($request);

            return null;
        });

        // Any 429 the API returns (including the wide per-IP ceilings
        // that remain on machine/admin endpoints) carries the same
        // contract as the per-phone auth limits: code, exact
        // retry_after_seconds, plain Arabic message, Retry-After.
        $exceptions->renderable(function (TooManyRequestsHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $retryAfter = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60));

            return response()->json([
                'message' => "حاولت مرات كثيرة في وقت قصير. انتظر {$retryAfter} ثانية ثم حاول مجدداً.",
                'code' => 'too_many_attempts',
                'retry_after_seconds' => $retryAfter,
            ], 429)->header('Retry-After', (string) $retryAfter);
        });

        $exceptions->renderable(function (HttpException $e, Request $request) use ($logForbidden) {
            if ($e->getStatusCode() !== 403) {
                return null;
            }

            $logForbidden($request);

            return null;
        });
    })->create();
