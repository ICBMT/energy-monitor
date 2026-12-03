<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\StoreDeviceCommandResultRequest;
use App\Models\DeviceCommand;
use App\Services\Devices\QueuesDeviceCommand;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class DeviceCommandController extends Controller
{
    /**
     * Hand the bridge the next commissioning command waiting for its meter.
     */
    public function index(
        Request $request,
        DeviceContext $deviceContext,
        QueuesDeviceCommand $queue,
    ): JsonResponse {
        $command = $queue->nextFor($deviceContext->from($request));

        return response()->json([
            'ok' => true,
            'commands' => $command === null ? [] : [[
                'id' => (int) $command->id,
                'type' => $command->type,
                'payload' => $command->payload ?? (object) [],
                'requested_at' => $command->requested_at->toIso8601String(),
                'expires_at' => $command->expires_at->toIso8601String(),
            ]],
        ]);
    }

    /**
     * Record what the meter answered.
     */
    public function result(
        StoreDeviceCommandResultRequest $request,
        DeviceContext $deviceContext,
        DeviceCommand $command,
        QueuesDeviceCommand $queue,
    ): JsonResponse {
        $device = $deviceContext->from($request);

        abort_unless((int) $command->device_id === (int) $device->id, 404);

        try {
            $queue->complete(
                $command,
                (string) $request->validated('status'),
                (array) $request->validated('output', []),
                $request->validated('error'),
            );

            return response()->json(['ok' => true]);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
