<?php

namespace Database\Factories;

use App\Enums\ChannelType;
use App\Models\Device;
use App\Models\MonitoringChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonitoringChannel>
 */
class MonitoringChannelFactory extends Factory
{
    protected $model = MonitoringChannel::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'name' => 'Main',
            'ct_input' => 1,
            'type' => ChannelType::AcPower,
            'ct_ratio' => 100,
            'calibration_factor' => 1,
            'enabled' => true,
        ];
    }
}
