<?php

namespace App\Services\Devices;

use App\Enums\ChannelType;
use App\Models\Device;
use App\Models\MonitoringChannel;
use App\Support\ChannelPayload;
use Illuminate\Support\Facades\DB;

class SyncsDeviceChannels
{
    /**
     * Make sure every CT input the meter reports has a channel in the panel.
     *
     * Only missing channels are created (named "CT n"); existing channels are
     * never renamed, disabled or remapped, so panel naming stays authoritative.
     *
     * @param  list<int>  $ctInputs
     * @return array{channels: list<array<string, mixed>>, created: list<int>}
     */
    public function handle(Device $device, array $ctInputs): array
    {
        return DB::transaction(function () use ($device, $ctInputs) {
            $existing = $device->channels()->pluck('ct_input')->map(fn ($ct) => (int) $ct)->all();
            $names = $device->channels()->pluck('name')->all();
            $created = [];

            foreach ($ctInputs as $ctInput) {
                $ctInput = (int) $ctInput;

                if (in_array($ctInput, $existing, true)) {
                    continue;
                }

                $name = $this->freeName($ctInput, $names);

                $channel = MonitoringChannel::query()->create([
                    'device_id' => $device->id,
                    'name' => $name,
                    'ct_input' => $ctInput,
                    'type' => ChannelType::Load,
                    'ct_ratio' => 100,
                    'calibration_factor' => 1.0,
                    'enabled' => true,
                ]);

                $names[] = $name;
                $existing[] = $ctInput;
                $created[] = (int) $channel->id;
            }

            return [
                'channels' => $device->channels()
                    ->orderByRaw('ct_input is null')
                    ->orderBy('ct_input')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (MonitoringChannel $channel) => ChannelPayload::make($channel))
                    ->values()
                    ->all(),
                'created' => $created,
            ];
        });
    }

    /**
     * @param  list<string>  $taken
     */
    private function freeName(int $ctInput, array $taken): string
    {
        $name = 'CT '.$ctInput;
        $suffix = 2;

        while (in_array($name, $taken, true)) {
            $name = 'CT '.$ctInput.' ('.$suffix.')';
            $suffix++;
        }

        return $name;
    }
}
