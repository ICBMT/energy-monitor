<?php

namespace App\Enums;

enum ChannelType: string
{
    case AcPower = 'ac_power';
    case DcPower = 'dc_power';
    case Solar = 'solar';
    case Grid = 'grid';
    case Load = 'load';

    public function label(): string
    {
        return match ($this) {
            self::AcPower => 'AC Power',
            self::DcPower => 'DC Power',
            self::Solar => 'Solar',
            self::Grid => 'Grid',
            self::Load => 'Load',
        };
    }
}
