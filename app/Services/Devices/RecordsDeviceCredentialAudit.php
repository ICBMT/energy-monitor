<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceCredentialAudit;
use App\Models\User;
use Illuminate\Http\Request;

class RecordsDeviceCredentialAudit
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function handle(
        Device $device,
        string $action,
        ?User $user = null,
        ?Request $request = null,
        array $meta = [],
    ): DeviceCredentialAudit {
        return DeviceCredentialAudit::query()->create([
            'device_id' => $device->id,
            'user_id' => $user?->id,
            'action' => $action,
            'ip_address' => $request?->ip(),
            'meta' => $meta === [] ? null : $meta,
            'created_at' => now(),
        ]);
    }
}
