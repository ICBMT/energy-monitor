<?php

namespace App\Services\Devices;

use App\Enums\DeviceStatus;
use App\Models\Device;

class RegistersDevice
{
    /**
     * @param  array{name?: string, firmware_version?: string, wifi_rssi?: int}  $payload
     */
    public function handle(Device $device, array $payload): Device
    {
        $device->forceFill([
            'name' => $payload['name'] ?? $device->name,
            'firmware_version' => $payload['firmware_version'] ?? $device->firmware_version,
            'wifi_rssi' => $payload['wifi_rssi'] ?? $device->wifi_rssi,
            'status' => DeviceStatus::Online,
            'last_seen_at' => now(),
        ])->save();

        return $device->fresh(['channels', 'site.company']);
    }
}
