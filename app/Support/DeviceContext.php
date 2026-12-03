<?php

namespace App\Support;

use App\Models\Device;
use Illuminate\Http\Request;

class DeviceContext
{
    public function from(Request $request): Device
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');

        return $device;
    }
}
