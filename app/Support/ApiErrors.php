<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ApiErrors
{
    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/*');
    }

    public static function render(Throwable $exception, ?Request $request = null): JsonResponse
    {
        $request ??= request();

        if ($exception instanceof ValidationException) {
            $message = collect($exception->errors())->flatten()->first();

            return self::json(
                'validation_failed',
                is_string($message) && $message !== ''
                    ? $message
                    : 'The request was invalid.',
                422,
            );
        }

        if ($exception instanceof AuthenticationException) {
            return self::json(
                'unauthorized',
                'Authentication is required.',
                401,
            );
        }

        if ($exception instanceof AuthorizationException) {
            return self::json(
                'forbidden',
                'You are not allowed to perform this action.',
                403,
            );
        }

        if ($exception instanceof ModelNotFoundException) {
            return self::json(
                'not_found',
                'The requested resource was not found.',
                404,
            );
        }

        if ($exception instanceof HttpExceptionInterface) {
            return self::fromHttpException($exception, $request);
        }

        self::logServerError($exception, $request);

        return self::json(
            'server_error',
            'Something went wrong. Please try again later.',
            500,
        );
    }

    public static function json(string $error, string $message, int $status): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => $error,
            'message' => $message,
        ], $status);
    }

    private static function fromHttpException(HttpExceptionInterface $exception, Request $request): JsonResponse
    {
        $status = $exception->getStatusCode();
        $rawMessage = trim($exception->getMessage());

        [$error, $fallback] = match ($status) {
            401 => ['unauthorized', 'Authentication is required.'],
            403 => ['forbidden', 'You are not allowed to perform this action.'],
            404 => ['not_found', 'The requested resource was not found.'],
            405 => ['method_not_allowed', 'Method not allowed.'],
            422 => ['invalid_request', 'The request was invalid.'],
            429 => ['too_many_requests', 'Too many requests. Try again shortly.'],
            503 => ['maintenance', 'The service is temporarily unavailable for maintenance.'],
            default => [
                $status >= 500 ? 'server_error' : 'request_failed',
                $status >= 500
                    ? 'Something went wrong. Please try again later.'
                    : 'Request failed.',
            ],
        };

        // Never expose internal 5xx exception text to API clients (including debug mode).
        if ($status >= 500) {
            if ($status === 503) {
                return self::json('maintenance', $fallback, 503);
            }

            self::logServerError($exception, $request);

            return self::json('server_error', $fallback, $status);
        }

        return self::json(
            $error,
            $rawMessage !== '' ? $rawMessage : $fallback,
            $status,
        );
    }

    private static function logServerError(Throwable $exception, Request $request): void
    {
        $device = $request->attributes->get('device');

        Log::error('API request failed', [
            'endpoint' => $request->method().' '.$request->path(),
            'device_id' => is_object($device) && isset($device->id) ? $device->id : null,
            'exception' => $exception->getMessage(),
            'exception_class' => $exception::class,
        ]);
    }
}
