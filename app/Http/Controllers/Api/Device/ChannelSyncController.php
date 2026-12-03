<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Device\SyncDeviceChannelsRequest;
use App\Services\Devices\SyncsDeviceChannels;
use App\Support\ApiErrors;
use App\Support\DeviceContext;
use Illuminate\Http\JsonResponse;
use Throwable;

class ChannelSyncController extends Controller
{
    public function store(
        SyncDeviceChannelsRequest $request,
        DeviceContext $deviceContext,
        SyncsDeviceChannels $syncsDeviceChannels,
    ): JsonResponse {
        try {
            $ctInputs = array_map('intval', (array) $request->validated('ct_inputs'));

            $result = $syncsDeviceChannels->handle(
                $deviceContext->from($request),
                $ctInputs,
            );

            return response()->json([
                'ok' => true,
                'channels' => $result['channels'],
                'created' => $result['created'],
            ]);
        } catch (Throwable $exception) {
            return ApiErrors::render($exception, $request);
        }
    }
}
