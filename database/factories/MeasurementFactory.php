<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Measurement>
 */
class MeasurementFactory extends Factory
{
    protected $model = Measurement::class;

    public function definition(): array
    {
        $power = fake()->randomFloat(3, 200, 2500);

        return [
            'device_id' => Device::factory(),
            'channel_id' => MonitoringChannel::factory(),
            'voltage' => fake()->randomFloat(3, 220, 240),
            'current' => fake()->randomFloat(4, 1, 12),
            'power' => $power,
            'power_factor' => fake()->randomFloat(4, 0.85, 1),
            'energy_wh' => fake()->randomFloat(3, 1, 50),
            'recorded_at' => now(),
        ];
    }
}
