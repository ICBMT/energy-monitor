<?php

namespace App\Http\Middleware;

use App\Support\ApiErrors;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirect plain HTTP to HTTPS (and mark cookies secure) when APP_FORCE_HTTPS=true.
 *
 * The app cannot terminate TLS itself; put it behind a TLS-terminating proxy or
 * web server and turn this on so every URL, cookie and redirect stays on HTTPS.
 */
class ForceHttps
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('energy.force_https')) {
            return $next($request);
        }

        if (! $request->secure()) {
            if ($request->isMethodSafe()) {
                return redirect()->secure($request->getRequestUri(), 301);
            }

            if (ApiErrors::appliesTo($request) || $request->expectsJson()) {
                return ApiErrors::json('https_required', 'This endpoint only accepts HTTPS.', 400);
            }

            return response('HTTPS is required.', 400);
        }

        URL::forceScheme('https');
        config(['session.secure' => true]);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        return $response;
    }
}
