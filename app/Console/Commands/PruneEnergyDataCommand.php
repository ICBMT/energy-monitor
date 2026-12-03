<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\DeviceIngestBatch;
use App\Models\Measurement;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PruneEnergyDataCommand extends Command
{
    protected $signature = 'energy:prune
                            {--days= : Keep raw measurements for this many days (default: ENERGY_RETENTION_DAYS)}
                            {--device= : Only prune one device (id or device_uuid)}
                            {--dry-run : Report what would be deleted without deleting}';

    protected $description = 'Delete raw measurements (and old upload/command records) past the retention window';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('energy.retention_days', 90)));
        $commandDays = max(1, (int) config('energy.command_retention_days', 30));
        $dryRun = (bool) $this->option('dry-run');
        $device = $this->resolveDevice();

        if ($device === false) {
            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $commandCutoff = now()->subDays($commandDays);

        $this->line("Retention: raw measurements older than {$days} day(s) (before {$cutoff->toDateTimeString()})");
        $this->line("           command history older than {$commandDays} day(s)");

        if ($device instanceof Device) {
            $this->line("Device: {$device->device_uuid} (#{$device->id})");
        }

        $measurements = $this->pruneMeasurements($cutoff, $device, $dryRun);
        $batches = $this->pruneBatches($cutoff, $device, $dryRun);
        $commands = $this->pruneCommands($commandCutoff, $device, $dryRun);

        $this->newLine();
        $this->table(
            ['Table', $dryRun ? 'Would delete' : 'Deleted'],
            [
                ['measurements', $measurements],
                ['device_ingest_batches', $batches],
                ['device_commands', $commands],
            ],
        );

        $this->info('Hourly and daily energy rollups are kept.');

        return self::SUCCESS;
    }

    private function resolveDevice(): Device|false|null
    {
        $option = $this->option('device');

        if (! is_string($option) || trim($option) === '') {
            return null;
        }

        $option = trim($option);
        $device = ctype_digit($option)
            ? Device::query()->find((int) $option)
            : Device::query()->where('device_uuid', $option)->first();

        if ($device === null) {
            $this->error("No device matches --device={$option}.");

            return false;
        }

        return $device;
    }

    private function pruneMeasurements(Carbon $cutoff, ?Device $device, bool $dryRun): int
    {
        $query = Measurement::query()->where('recorded_at', '<', $cutoff);

        if ($device !== null) {
            $query->where('device_id', $device->id);
        }

        if ($dryRun) {
            return (int) $query->count();
        }

        $deleted = 0;

        do {
            $ids = (clone $query)->orderBy('id')->limit(1000)->pluck('id');
            $count = $ids->count();

            if ($count > 0) {
                $deleted += Measurement::query()->whereIn('id', $ids)->delete();
            }
        } while ($count === 1000);

        return $deleted;
    }

    private function pruneBatches(Carbon $cutoff, ?Device $device, bool $dryRun): int
    {
        $query = DeviceIngestBatch::query()->where('recorded_at', '<', $cutoff);

        if ($device !== null) {
            $query->where('device_id', $device->id);
        }

        return $dryRun ? (int) $query->count() : (int) $query->delete();
    }

    private function pruneCommands(Carbon $cutoff, ?Device $device, bool $dryRun): int
    {
        $query = DeviceCommand::query()->where('requested_at', '<', $cutoff);

        if ($device !== null) {
            $query->where('device_id', $device->id);
        }

        return $dryRun ? (int) $query->count() : (int) $query->delete();
    }
}
