<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\Devices\ManagesDeviceCredentials;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ProvisionDevicesCommand extends Command
{
    protected $signature = 'devices:provision
                            {count? : Number of devices to create (omit when using --uuids)}
                            {--uuids= : Comma-separated UUIDs, or a path to a file with one UUID per line}
                            {--prefix= : Optional device_uuid prefix when generating UUIDs}
                            {--path= : Optional CSV output path relative to storage/app}';

    protected $description = 'Provision unclaimed devices and print a CSV for sticker printing';

    public function handle(ManagesDeviceCredentials $credentials): int
    {
        $uuidsOption = $this->option('uuids');
        $deviceUuids = $this->resolveUuids(is_string($uuidsOption) ? $uuidsOption : null);

        if ($deviceUuids === null && $this->argument('count') === null) {
            $this->error('Provide {count} or --uuids=...');

            return self::FAILURE;
        }

        if ($deviceUuids !== null && $this->argument('count') !== null) {
            $this->error('Use either {count} or --uuids, not both.');

            return self::FAILURE;
        }

        if ($deviceUuids !== null) {
            if ($deviceUuids === []) {
                $this->error('No UUIDs found in --uuids.');

                return self::FAILURE;
            }

            $invalid = array_values(array_filter(
                $deviceUuids,
                static fn (string $uuid): bool => ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $uuid),
            ));
            if ($invalid !== []) {
                $this->error('Invalid UUID(s): '.implode(', ', array_slice($invalid, 0, 5)));

                return self::FAILURE;
            }

            $existing = Device::query()->whereIn('device_uuid', $deviceUuids)->pluck('device_uuid')->all();
            if ($existing !== []) {
                $this->error('Already provisioned: '.implode(', ', $existing));

                return self::FAILURE;
            }

            $this->info('Provisioning '.count($deviceUuids).' device(s) from UUID list...');
            $results = $credentials->provisionMany(deviceUuids: $deviceUuids);
        } else {
            $count = max(1, (int) $this->argument('count'));
            $prefix = $this->option('prefix') ?: null;
            $this->info("Provisioning {$count} device(s)...");
            $results = $credentials->provisionMany(
                count: $count,
                uuidPrefix: is_string($prefix) ? $prefix : null,
            );
        }

        $csv = $credentials->stickerCsv($results);
        $relativePath = $this->option('path') ?: ('device-stickers/'.now()->format('Ymd-His').'.csv');

        Storage::disk('local')->put($relativePath, $csv);
        $absolute = Storage::disk('local')->path($relativePath);

        $this->newLine();
        $this->line($csv);
        $this->info("CSV written to: {$absolute}");

        return self::SUCCESS;
    }

    /**
     * @return list<string>|null
     */
    private function resolveUuids(?string $option): ?array
    {
        if ($option === null || trim($option) === '') {
            return null;
        }

        $trimmed = trim($option);

        if (is_file($trimmed)) {
            $contents = file_get_contents($trimmed);
            if ($contents === false) {
                $this->error("Could not read UUID file: {$trimmed}");

                return [];
            }
            $parts = preg_split('/[\s,]+/', $contents, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } else {
            $parts = preg_split('/[\s,]+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return array_values(array_map(
            static fn (string $uuid): string => trim($uuid),
            $parts,
        ));
    }
}
