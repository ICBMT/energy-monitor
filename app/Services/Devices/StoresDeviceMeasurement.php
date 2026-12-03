<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StoresDeviceMeasurement
{
    /**
     * @param  array{
     *     channel_id?: int,
     *     channel_name?: string,
     *     voltage?: float|int|string|null,
     *     current?: float|int|string|null,
     *     power?: float|int|string|null,
     *     power_factor?: float|int|string|null,
     *     energy_wh?: float|int|string|null,
     *     min_voltage?: float|int|string|null,
     *     max_voltage?: float|int|string|null,
     *     min_current?: float|int|string|null,
     *     max_current?: float|int|string|null,
     *     recorded_at?: string|null,
     *     wifi_rssi?: int|null,
     *     firmware_version?: string|null
     * }  $payload
     */
    public function handle(Device $device, array $payload): Measurement
    {
        return DB::transaction(function () use ($device, $payload) {
            $channel = $this->resolveChannel($device, $payload);
            $recordedAt = isset($payload['recorded_at'])
                ? Carbon::parse($payload['recorded_at'])
                : now();

            $measurement = Measurement::query()->create([
                'device_id' => $device->id,
                'channel_id' => $channel->id,
                'voltage' => $payload['voltage'] ?? null,
                'current' => $payload['current'] ?? null,
                'power' => $payload['power'] ?? null,
                'power_factor' => $payload['power_factor'] ?? null,
                'energy_wh' => $payload['energy_wh'] ?? null,
                'min_voltage' => $payload['min_voltage'] ?? null,
                'max_voltage' => $payload['max_voltage'] ?? null,
                'min_current' => $payload['min_current'] ?? null,
                'max_current' => $payload['max_current'] ?? null,
                'recorded_at' => $recordedAt,
            ]);

            $device->markSeen(
                wifiRssi: isset($payload['wifi_rssi']) ? (int) $payload['wifi_rssi'] : null,
                firmwareVersion: $payload['firmware_version'] ?? null,
            );

            $this->upsertAggregates($device, $channel, $measurement, $recordedAt);

            return $measurement->load('channel');
        });
    }

    /**
     * @param  array{channel_id?: int, channel_name?: string}  $payload
     */
    private function resolveChannel(Device $device, array $payload): MonitoringChannel
    {
        if (! empty($payload['channel_id'])) {
            $channel = $device->channels()
                ->whereKey($payload['channel_id'])
                ->first();

            if ($channel === null) {
                $this->abortInvalidChannel(
                    $device,
                    'channel_id '.$payload['channel_id'].' does not belong to this device.',
                );
            }

            if (! $channel->enabled) {
                $this->abortInvalidChannel(
                    $device,
                    'Channel '.$channel->id.' ('.$channel->name.') is disabled.',
                );
            }

            return $channel;
        }

        if (! empty($payload['channel_name'])) {
            $channel = $device->channels()
                ->where('name', $payload['channel_name'])
                ->first();

            if ($channel === null) {
                $this->abortInvalidChannel(
                    $device,
                    'Unknown channel_name "'.$payload['channel_name'].'".',
                );
            }

            if (! $channel->enabled) {
                $this->abortInvalidChannel(
                    $device,
                    'Channel '.$channel->id.' ('.$channel->name.') is disabled.',
                );
            }

            return $channel;
        }

        $enabled = $device->channels()
            ->where('enabled', true)
            ->orderBy('id')
            ->get();

        if ($enabled->isEmpty()) {
            $this->abortInvalidChannel(
                $device,
                'No enabled channels exist on this device. Send channel_id.',
            );
        }

        if ($enabled->count() > 1) {
            $this->abortInvalidChannel(
                $device,
                'channel_id is required when the device has multiple channels.',
            );
        }

        return $enabled->first();
    }

    /**
     * @return never
     */
    private function abortInvalidChannel(Device $device, string $reason): void
    {
        $ids = $device->channels()
            ->where('enabled', true)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $list = $ids === [] ? 'none' : implode(', ', $ids);

        abort(422, $reason.' Valid channel_id values: '.$list.'.');
    }

    private function upsertAggregates(
        Device $device,
        MonitoringChannel $channel,
        Measurement $measurement,
        Carbon $recordedAt,
    ): void {
        $power = $measurement->power !== null ? (float) $measurement->power : null;
        $energyWh = $measurement->energy_wh !== null ? (float) $measurement->energy_wh : null;
        $intervalSeconds = $device->measurementIntervalSeconds();

        // Prefer device-reported interval energy; otherwise estimate from instantaneous power.
        $deltaKwh = $energyWh !== null
            ? $energyWh / 1000
            : ($power !== null ? ($power / 1000) * ($intervalSeconds / 3600) : 0.0);

        $hourly = EnergyHourly::query()->firstOrNew([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => $recordedAt->toDateString(),
            'hour' => (int) $recordedAt->format('G'),
        ]);

        $hourly->energy_kwh = (float) ($hourly->energy_kwh ?? 0) + $deltaKwh;
        $hourly->max_power = max((float) ($hourly->max_power ?? 0), $power ?? 0) ?: $hourly->max_power;
        $hourly->avg_power = $this->runningAverage($hourly->avg_power, $power);
        $hourly->save();

        $daily = EnergyDaily::query()->firstOrNew([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => $recordedAt->toDateString(),
        ]);

        $daily->energy_kwh = (float) ($daily->energy_kwh ?? 0) + $deltaKwh;
        $daily->peak_power = max((float) ($daily->peak_power ?? 0), $power ?? 0) ?: $daily->peak_power;
        $daily->avg_power = $this->runningAverage($daily->avg_power, $power);
        $daily->save();
    }

    private function runningAverage(mixed $current, ?float $next): ?float
    {
        if ($next === null) {
            return $current !== null ? (float) $current : null;
        }

        if ($current === null) {
            return $next;
        }

        return (((float) $current) + $next) / 2;
    }
}
