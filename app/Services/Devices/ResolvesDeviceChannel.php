<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\MonitoringChannel;

class ResolvesDeviceChannel
{
    /**
     * Find the channel a reading belongs to.
     *
     * Readings may address a channel by `channel_id`, by its physical `ct_input`
     * (what the meter reports), or by `channel_name`. A device with exactly one
     * enabled channel may omit all three.
     *
     * @param  array{channel_id?: int|string|null, ct_input?: int|string|null, channel_name?: string|null}  $payload
     */
    public function resolve(Device $device, array $payload): MonitoringChannel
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

            return $this->ensureEnabled($device, $channel);
        }

        if (! empty($payload['ct_input'])) {
            $channel = $device->channels()
                ->where('ct_input', (int) $payload['ct_input'])
                ->first();

            if ($channel === null) {
                $this->abortInvalidChannel(
                    $device,
                    'ct_input '.$payload['ct_input'].' is not mapped to a channel on this device.',
                );
            }

            return $this->ensureEnabled($device, $channel);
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

            return $this->ensureEnabled($device, $channel);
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

    private function ensureEnabled(Device $device, MonitoringChannel $channel): MonitoringChannel
    {
        if (! $channel->enabled) {
            $this->abortInvalidChannel(
                $device,
                'Channel '.$channel->id.' ('.$channel->name.') is disabled.',
            );
        }

        return $channel;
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
}
