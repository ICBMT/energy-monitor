<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\StoreCommissioningRequest;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;

class CommissioningController extends Controller
{
    /**
     * Store the latest commissioning snapshot the bridge read from the meter
     * (pin table, calibration, raw CT readings).
     */
    public function store(
        StoreCommissioningRequest $request,
        DeviceContext $deviceContext,
    ): JsonResponse {
        $device = $deviceContext->from($request);

        $device->forceFill([
            'commissioning_snapshot' => $request->validated(),
            'commissioning_at' => now(),
        ])->save();

        return response()->json([
            'ok' => true,
            'captured_at' => $device->commissioning_at->toIso8601String(),
        ]);
    }
}
