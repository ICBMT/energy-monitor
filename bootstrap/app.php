<?php

use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\ApiErrors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // The config repository is not loaded yet here, so read the proxy list from the environment.
        $middleware->trustProxies(at: (function (): array|string|null {
            $raw = trim((string) env('TRUSTED_PROXIES', ''));

            if ($raw === '') {
                return null;
            }

            // "*" must stay a string: the framework then trusts whichever address the proxy connects from.
            if ($raw === '*') {
                return '*';
            }

            $proxies = array_values(array_filter(array_map('trim', explode(',', $raw))));

            return $proxies === [] ? null : $proxies;
        })());
        // Appended, not prepended: it must run after TrustProxies so a request
        // forwarded over HTTPS by a trusted proxy counts as secure.
        $middleware->append(ForceHttps::class);
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! ApiErrors::appliesTo($request)) {
                return null;
            }

            return ApiErrors::render($exception, $request);
        });
    })->create();
