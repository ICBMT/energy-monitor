<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\MonitoringChannel;
use App\Services\Devices\AggregatesChannelEnergy as Aggregator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Queued variant of the energy rollup, enabled with ENERGY_QUEUE_AGGREGATES=true.
 *
 * Ingestion stays synchronous by default; the queue is for deployments that want
 * the device's upload to return before the rollups are written.
 */
class AggregateChannelEnergy implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $deviceId,
        public readonly int $channelId,
        public readonly float $deltaKwh,
        public readonly ?float $power,
        public readonly string $recordedAt,
    ) {}

    public function handle(Aggregator $aggregates): void
    {
        $device = Device::query()->find($this->deviceId);
        $channel = MonitoringChannel::query()->find($this->channelId);

        // The device or channel may have been removed while the job waited.
        if ($device === null || $channel === null || (int) $channel->device_id !== (int) $device->id) {
            return;
        }

        $aggregates->handle(
            $device,
            $channel,
            $this->deltaKwh,
            $this->power,
            Carbon::parse($this->recordedAt),
        );
    }
}
