<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\Devices\ManagesDeviceCredentials;
use App\Support\ApiErrors;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDevice
{
    public function __construct(
        private readonly ManagesDeviceCredentials $credentials,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->tokenFrom($request);

        if ($token === null) {
            return ApiErrors::json(
                'device_token_required',
                'Device token is required.',
                401,
            );
        }

        $device = Device::findByDeviceToken($token);

        if ($device === null) {
            return ApiErrors::json(
                'invalid_device_token',
                'Invalid device token.',
                401,
            );
        }

        if ($device->is_released || $device->credentialsStatus() === 'released') {
            return ApiErrors::json(
                'device_released',
                'This device has been released. Run activation again after it is claimed.',
                401,
            );
        }

        $request->attributes->set('device', $device);
        $request->attributes->set('device_token_presented', $token);
        $request->setUserResolver(fn () => $device);

        $this->credentials->finalizeRotationIfNeeded($device, $token);

        return $next($request);
    }

    private function tokenFrom(Request $request): ?string
    {
        $header = $request->header('X-Device-Token');

        if (is_string($header) && $header !== '') {
            return $header;
        }

        $bearer = $request->bearerToken();

        return is_string($bearer) && $bearer !== '' ? $bearer : null;
    }
}
