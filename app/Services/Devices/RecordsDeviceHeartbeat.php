<?php

namespace App\Services\Devices;

use App\Models\Device;

class RecordsDeviceHeartbeat
{
    /**
     * @param  array{wifi_rssi?: int|null, firmware_version?: string|null}  $payload
     */
    public function handle(Device $device, array $payload = []): Device
    {
        $device->markSeen(
            wifiRssi: isset($payload['wifi_rssi']) ? (int) $payload['wifi_rssi'] : null,
            firmwareVersion: $payload['firmware_version'] ?? null,
        );

        return $device->fresh(['channels']);
    }
}
