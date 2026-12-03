<?php

namespace App\Services\Devices;

use App\Models\Device;
use Illuminate\Http\Request;

class BuildsDeviceConfig
{
    /**
     * @return array<string, mixed>
     */
    public function handle(Device $device, ?Request $request = null): array
    {
        $device->loadMissing(['channels', 'site.company']);

        $presentedToken = $request?->attributes->get('device_token_presented');
        $usingPreviousToken = is_string($presentedToken) && $device->previousTokenMatches($presentedToken);

        $config = [
            'device' => [
                'id' => $device->id,
                'device_uuid' => $device->device_uuid,
                'name' => $device->name,
                'firmware_version' => $device->firmware_version,
                'status' => $device->status->value,
            ],
            'site' => $device->site ? [
                'id' => $device->site->id,
                'name' => $device->site->name,
                'timezone' => $device->site->timezone,
                'company' => $device->site->company?->name,
            ] : null,
            'channels' => $device->channels()
                ->where('enabled', true)
                ->orderBy('id')
                ->get()
                ->map(fn ($channel) => [
                    'id' => $channel->id,
                    'name' => $channel->name,
                    'ct_input' => $channel->ct_input,
                    'type' => $channel->type->value,
                    'ct_ratio' => (float) $channel->ct_ratio,
                    'calibration_factor' => (float) $channel->calibration_factor,
                ])
                ->values()
                ->all(),
            'reporting' => [
                'measurement_interval_seconds' => $device->measurementIntervalSeconds(),
                'heartbeat_interval_seconds' => 30,
            ],
            'credentials_status' => $this->mapCredentialsStatus($device),
        ];

        if ($usingPreviousToken && $device->hasPendingRotation()) {
            $config['device_credentials'] = [
                'new_device_token' => $device->plainDeviceToken(),
                'rotation_id' => $device->rotation_id,
            ];
        }

        return $config;
    }

    /**
     * Public contract values: ok | rotation_pending | released
     */
    private function mapCredentialsStatus(Device $device): string
    {
        return match ($device->credentialsStatus()) {
            'released' => 'released',
            'rotation_pending' => 'rotation_pending',
            default => 'ok',
        };
    }
}
