<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\ActivateDeviceRequest;
use App\Services\Devices\ManagesDeviceCredentials;
use App\Support\ApiErrors;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ActivateController extends Controller
{
    public function __invoke(
        ActivateDeviceRequest $request,
        ManagesDeviceCredentials $credentials,
    ): JsonResponse {
        try {
            $result = $credentials->activate(
                $request->validated('device_uuid'),
                $request->validated('claim_code'),
                $request,
            );

            if ($result['status'] === 'pending') {
                return response()->json([
                    'ok' => true,
                    'status' => 'pending',
                ], 202);
            }

            return response()->json([
                'ok' => true,
                'status' => 'claimed',
                'device_token' => $result['device_token'],
            ]);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 409) {
                return response()->json([
                    'ok' => false,
                    'error' => 'already_activated',
                    'status' => 'already_activated',
                    'message' => 'Device already activated.',
                ], 409);
            }

            if ($exception->getStatusCode() === 403) {
                return response()->json([
                    'ok' => false,
                    'error' => 'invalid_claim_code',
                    'message' => 'The claim code does not match this device.',
                ], 403);
            }

            return ApiErrors::render($exception, $request);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
