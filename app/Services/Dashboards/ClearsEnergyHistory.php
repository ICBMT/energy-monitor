<?php

namespace App\Services\Dashboards;

use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\Measurement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ClearsEnergyHistory
{
    /**
     * @return array{measurements: int, hourly: int, daily: int}
     */
    public function handle(Device $device, Carbon $start, Carbon $end): array
    {
        return DB::transaction(function () use ($device, $start, $end) {
            $measurements = Measurement::query()
                ->where('device_id', $device->id)
                ->whereBetween('recorded_at', [$start, $end])
                ->delete();

            $hourly = EnergyHourly::query()
                ->where('device_id', $device->id)
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->delete();

            $daily = EnergyDaily::query()
                ->where('device_id', $device->id)
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->delete();

            return [
                'measurements' => $measurements,
                'hourly' => $hourly,
                'daily' => $daily,
            ];
        });
    }

    /**
     * Remove all readings and aggregate history for a device.
     * Does not touch channels, credentials, or the device itself.
     *
     * @return array{measurements: int, hourly: int, daily: int}
     */
    public function clearAll(Device $device): array
    {
        return DB::transaction(function () use ($device) {
            $measurements = Measurement::query()
                ->where('device_id', $device->id)
                ->delete();

            $hourly = EnergyHourly::query()
                ->where('device_id', $device->id)
                ->delete();

            $daily = EnergyDaily::query()
                ->where('device_id', $device->id)
                ->delete();

            return [
                'measurements' => $measurements,
                'hourly' => $hourly,
                'daily' => $daily,
            ];
        });
    }
}
