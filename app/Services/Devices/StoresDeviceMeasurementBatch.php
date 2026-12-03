<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceIngestBatch;
use App\Models\Measurement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StoresDeviceMeasurementBatch
{
    public function __construct(
        private readonly ResolvesDeviceChannel $channels,
        private readonly StoresDeviceMeasurement $stores,
    ) {}

    /**
     * Store every reading of one upload atomically.
     *
     * The batch id makes the upload idempotent: a bridge that retries after a
     * timeout receives the original result instead of creating duplicate rows
     * (which would double-count energy).
     *
     * @param  array{
     *     batch_id: string,
     *     recorded_at?: string|null,
     *     voltage?: float|int|string|null,
     *     firmware_version?: string|null,
     *     wifi_rssi?: int|null,
     *     readings: list<array<string, mixed>>
     * }  $payload
     * @return array{duplicate: bool, batch_id: string, recorded_at: string, measurements: list<array{measurement_id: int, channel_id: int, ct_input: int|null}>}
     */
    public function handle(Device $device, array $payload): array
    {
        return DB::transaction(function () use ($device, $payload) {
            $existing = DeviceIngestBatch::query()
                ->where('device_id', $device->id)
                ->where('batch_id', $payload['batch_id'])
                ->first();

            if ($existing !== null) {
                return [
                    'duplicate' => true,
                    'batch_id' => $existing->batch_id,
                    'recorded_at' => $existing->recorded_at->toIso8601String(),
                    'measurements' => $this->presentStored($existing),
                ];
            }

            $recordedAt = isset($payload['recorded_at'])
                ? Carbon::parse($payload['recorded_at'])
                : now();

            $seen = [];
            $measurements = [];

            foreach ($payload['readings'] as $reading) {
                $channel = $this->channels->resolve($device, $reading);

                if (isset($seen[$channel->id])) {
                    abort(422, 'The batch contains more than one reading for channel '.$channel->id.' ('.$channel->name.').');
                }

                $seen[$channel->id] = true;

                $measurement = Measurement::query()->create([
                    'device_id' => $device->id,
                    'channel_id' => $channel->id,
                    'voltage' => $reading['voltage'] ?? $payload['voltage'] ?? null,
                    'current' => $reading['current'] ?? null,
                    'power' => $reading['power'] ?? null,
                    'power_factor' => $reading['power_factor'] ?? null,
                    'energy_wh' => $reading['energy_wh'] ?? null,
                    'min_voltage' => $reading['min_voltage'] ?? null,
                    'max_voltage' => $reading['max_voltage'] ?? null,
                    'min_current' => $reading['min_current'] ?? null,
                    'max_current' => $reading['max_current'] ?? null,
                    'recorded_at' => $recordedAt,
                ]);

                $this->stores->aggregate(
                    $device,
                    $channel,
                    $measurement->power === null ? null : (float) $measurement->power,
                    $measurement->energy_wh === null ? null : (float) $measurement->energy_wh,
                    $recordedAt,
                );

                $measurements[] = [
                    'measurement_id' => (int) $measurement->id,
                    'channel_id' => (int) $channel->id,
                    'ct_input' => $channel->ct_input === null ? null : (int) $channel->ct_input,
                ];
            }

            $device->markSeen(
                wifiRssi: isset($payload['wifi_rssi']) ? (int) $payload['wifi_rssi'] : null,
                firmwareVersion: $payload['firmware_version'] ?? null,
            );

            DeviceIngestBatch::query()->create([
                'device_id' => $device->id,
                'batch_id' => $payload['batch_id'],
                'measurement_count' => count($measurements),
                'recorded_at' => $recordedAt,
                'measurement_ids' => array_column($measurements, 'measurement_id'),
            ]);

            return [
                'duplicate' => false,
                'batch_id' => $payload['batch_id'],
                'recorded_at' => $recordedAt->toIso8601String(),
                'measurements' => $measurements,
            ];
        });
    }

    /**
     * @return list<array{measurement_id: int, channel_id: int, ct_input: int|null}>
     */
    private function presentStored(DeviceIngestBatch $batch): array
    {
        $rows = Measurement::query()
            ->with('channel')
            ->whereIn('id', $batch->measurement_ids)
            ->get()
            ->keyBy('id');

        $presented = [];

        foreach ($batch->measurement_ids as $id) {
            $measurement = $rows->get($id);

            if ($measurement === null) {
                continue;
            }

            $presented[] = [
                'measurement_id' => (int) $measurement->id,
                'channel_id' => (int) $measurement->channel_id,
                'ct_input' => $measurement->channel?->ct_input === null ? null : (int) $measurement->channel->ct_input,
            ];
        }

        return $presented;
    }
}
