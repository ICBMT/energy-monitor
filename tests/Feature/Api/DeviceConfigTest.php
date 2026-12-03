<?php

namespace Tests\Feature\Api;

use App\Models\Device;
use App\Models\MonitoringChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_device_config_includes_enabled_channels_with_ct_input(): void
    {
        $device = Device::factory()->create([
            'device_uuid' => 'esp32-config-0001',
            'name' => 'Config Meter',
            'firmware_version' => '1.2.0',
        ]);

        $bulb = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
            'enabled' => true,
        ]);

        $ac = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'AC',
            'ct_input' => 2,
            'enabled' => true,
        ]);

        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Spare',
            'ct_input' => null,
            'enabled' => false,
        ]);

        $response = $this->getJson(route('api.device.config'), [
            'X-Device-Token' => $device->device_token,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('config.device.device_uuid', 'esp32-config-0001')
            ->assertJsonPath('config.reporting.measurement_interval_seconds', 60);

        $channels = $response->json('config.channels');

        $this->assertCount(2, $channels);
        $this->assertEquals([
            [
                'id' => $bulb->id,
                'name' => 'Bulb',
                'ct_input' => 1,
                'type' => 'ac_power',
                'ct_ratio' => 100,
                'calibration_factor' => 1,
            ],
            [
                'id' => $ac->id,
                'name' => 'AC',
                'ct_input' => 2,
                'type' => 'ac_power',
                'ct_ratio' => 100,
                'calibration_factor' => 1,
            ],
        ], $channels);
    }
}
