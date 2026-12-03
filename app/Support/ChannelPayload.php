<?php

namespace App\Support;

use App\Models\MonitoringChannel;

final class ChannelPayload
{
    /**
     * The channel shape shared by the device config and the channel sync endpoint.
     *
     * @return array{id: int, name: string, ct_input: int|null, type: string, ct_ratio: float, calibration_factor: float, enabled: bool}
     */
    public static function make(MonitoringChannel $channel): array
    {
        return [
            'id' => (int) $channel->id,
            'name' => (string) $channel->name,
            'ct_input' => $channel->ct_input === null ? null : (int) $channel->ct_input,
            'type' => $channel->type->value,
            'ct_ratio' => (float) $channel->ct_ratio,
            'calibration_factor' => (float) $channel->calibration_factor,
            'enabled' => (bool) $channel->enabled,
        ];
    }
}
