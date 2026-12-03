<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\StoreMeasurementRequest;
use App\Services\Devices\StoresDeviceMeasurement;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Throwable;

class MeasurementController extends Controller
{
    public function store(
        StoreMeasurementRequest $request,
        DeviceContext $deviceContext,
        StoresDeviceMeasurement $storesDeviceMeasurement,
    ): JsonResponse {
        try {
            $measurement = $storesDeviceMeasurement->handle(
                $deviceContext->from($request),
                $request->validated(),
            );

            return response()->json([
                'ok' => true,
                'measurement_id' => $measurement->id,
                'recorded_at' => $measurement->recorded_at->toIso8601String(),
            ], 201);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
