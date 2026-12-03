<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Services\Devices\BuildsDeviceConfig;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ConfigController extends Controller
{
    public function __invoke(
        Request $request,
        DeviceContext $deviceContext,
        BuildsDeviceConfig $buildsDeviceConfig,
    ): JsonResponse {
        try {
            return response()->json([
                'ok' => true,
                'config' => $buildsDeviceConfig->handle($deviceContext->from($request), $request),
            ]);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
