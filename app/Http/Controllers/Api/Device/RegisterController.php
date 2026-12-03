<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\RegisterDeviceRequest;
use App\Services\Devices\BuildsDeviceConfig;
use App\Services\Devices\RegistersDevice;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Throwable;

class RegisterController extends Controller
{
    public function __invoke(
        RegisterDeviceRequest $request,
        DeviceContext $deviceContext,
        RegistersDevice $registersDevice,
        BuildsDeviceConfig $buildsDeviceConfig,
    ): JsonResponse {
        try {
            $device = $registersDevice->handle(
                $deviceContext->from($request),
                $request->validated(),
            );

            return response()->json([
                'ok' => true,
                'message' => 'Device registered.',
                'config' => $buildsDeviceConfig->handle($device, $request),
            ]);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
