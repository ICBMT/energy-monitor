<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\MonitoringChannel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

class AggregatesChannelEnergy
{
    /**
     * Fold one reading into the hourly and daily energy rollups.
     *
     * @param  float  $deltaKwh  Energy for this reading, in kWh.
     * @param  float|null  $power  Instantaneous power, in watts.
     */
    public function handle(Device $device, MonitoringChannel $channel, float $deltaKwh, ?float $power, Carbon $recordedAt): void
    {
        $date = $recordedAt->toDateString();

        $this->foldHourly($device->id, $channel->id, $date, (int) $recordedAt->format('G'), $deltaKwh, $power);
        $this->foldDaily($device->id, $channel->id, $date, $deltaKwh, $power);
    }

    private function foldHourly(int $deviceId, int $channelId, string $date, int $hour, float $deltaKwh, ?float $power): void
    {
        $row = $this->findHourly($deviceId, $channelId, $date, $hour);

        if ($row === null) {
            $row = new EnergyHourly([
                'device_id' => $deviceId,
                'channel_id' => $channelId,
                'date' => $date,
                'hour' => $hour,
            ]);
        }

        $this->fold($row, $deltaKwh, $power, 'max_power');
        $this->save($row, fn () => $this->findHourly($deviceId, $channelId, $date, $hour), $deltaKwh, $power, 'max_power');
    }

    private function foldDaily(int $deviceId, int $channelId, string $date, float $deltaKwh, ?float $power): void
    {
        $row = $this->findDaily($deviceId, $channelId, $date);

        if ($row === null) {
            $row = new EnergyDaily([
                'device_id' => $deviceId,
                'channel_id' => $channelId,
                'date' => $date,
            ]);
        }

        $this->fold($row, $deltaKwh, $power, 'peak_power');
        $this->save($row, fn () => $this->findDaily($deviceId, $channelId, $date), $deltaKwh, $power, 'peak_power');
    }

    private function findHourly(int $deviceId, int $channelId, string $date, int $hour): ?EnergyHourly
    {
        return EnergyHourly::query()
            ->where('device_id', $deviceId)
            ->where('channel_id', $channelId)
            ->whereDate('date', $date)
            ->where('hour', $hour)
            ->first();
    }

    private function findDaily(int $deviceId, int $channelId, string $date): ?EnergyDaily
    {
        return EnergyDaily::query()
            ->where('device_id', $deviceId)
            ->where('channel_id', $channelId)
            ->whereDate('date', $date)
            ->first();
    }

    /**
     * @param  callable(): (EnergyHourly|EnergyDaily|null)  $reload
     */
    private function save(EnergyHourly|EnergyDaily $row, callable $reload, float $deltaKwh, ?float $power, string $peakColumn): void
    {
        try {
            $row->save();
        } catch (UniqueConstraintViolationException $exception) {
            // Another upload created the rollup row between the lookup and the insert.
            $existing = $reload();

            if ($existing === null) {
                throw $exception;
            }

            $this->fold($existing, $deltaKwh, $power, $peakColumn);
            $existing->save();
        }
    }

    private function fold(EnergyHourly|EnergyDaily $row, float $deltaKwh, ?float $power, string $peakColumn): void
    {
        $row->energy_kwh = (float) ($row->energy_kwh ?? 0) + $deltaKwh;

        if ($power === null) {
            return;
        }

        $previousAverage = $row->avg_power === null ? null : (float) $row->avg_power;
        $count = (int) ($row->sample_count ?? 0);

        if ($previousAverage === null) {
            $row->avg_power = $power;
            $row->sample_count = 1;
        } else {
            // Rows written before sample_count existed count as a single sample.
            if ($count === 0) {
                $count = 1;
            }

            $row->avg_power = ($previousAverage * $count + $power) / ($count + 1);
            $row->sample_count = $count + 1;
        }

        $peak = $row->{$peakColumn};
        $row->{$peakColumn} = $peak === null ? $power : max((float) $peak, $power);
    }
}
