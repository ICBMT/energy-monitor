<?php

namespace App\Services\Devices;

use App\Jobs\AggregateChannelEnergy;
use App\Models\Device;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StoresDeviceMeasurement
{
    public function __construct(
        private readonly ResolvesDeviceChannel $channels,
        private readonly AggregatesChannelEnergy $aggregates,
    ) {}

    /**
     * @param  array{
     *     channel_id?: int,
     *     ct_input?: int,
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
            $channel = $this->channels->resolve($device, $payload);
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

            $this->aggregate(
                $device,
                $channel,
                $measurement->power === null ? null : (float) $measurement->power,
                $measurement->energy_wh === null ? null : (float) $measurement->energy_wh,
                $recordedAt,
            );

            return $measurement->load('channel');
        });
    }

    /**
     * Fold a reading into the energy rollups, inline or through the queue.
     *
     * Prefers device-reported interval energy; otherwise estimates it from
     * instantaneous power over the device's reporting interval.
     */
    public function aggregate(
        Device $device,
        MonitoringChannel $channel,
        ?float $power,
        ?float $energyWh,
        Carbon $recordedAt,
    ): void {
        $deltaKwh = $energyWh !== null
            ? $energyWh / 1000
            : ($power !== null ? ($power / 1000) * ($device->measurementIntervalSeconds() / 3600) : 0.0);

        if (config('energy.queue_aggregates')) {
            AggregateChannelEnergy::dispatch(
                $device->id,
                $channel->id,
                $deltaKwh,
                $power,
                $recordedAt->toIso8601String(),
            );

            return;
        }

        $this->aggregates->handle($device, $channel, $deltaKwh, $power, $recordedAt);
    }
}
