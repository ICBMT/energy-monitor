<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\HeartbeatDeviceRequest;
use App\Services\Devices\RecordsDeviceHeartbeat;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Throwable;

class HeartbeatController extends Controller
{
    public function __invoke(
        HeartbeatDeviceRequest $request,
        DeviceContext $deviceContext,
        RecordsDeviceHeartbeat $recordsDeviceHeartbeat,
    ): JsonResponse {
        try {
            $device = $recordsDeviceHeartbeat->handle(
                $deviceContext->from($request),
                $request->validated(),
            );

            return response()->json([
                'ok' => true,
                'status' => $device->status->value,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'server_time' => now()->toIso8601String(),
            ]);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
