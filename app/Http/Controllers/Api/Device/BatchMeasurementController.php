<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\StoreMeasurementBatchRequest;
use App\Services\Devices\StoresDeviceMeasurementBatch;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Throwable;

class BatchMeasurementController extends Controller
{
    public function store(
        StoreMeasurementBatchRequest $request,
        DeviceContext $deviceContext,
        StoresDeviceMeasurementBatch $storesDeviceMeasurementBatch,
    ): JsonResponse {
        try {
            $result = $storesDeviceMeasurementBatch->handle(
                $deviceContext->from($request),
                $request->validated(),
            );

            return response()->json(
                ['ok' => true] + $result,
                $result['duplicate'] ? 200 : 201,
            );
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
