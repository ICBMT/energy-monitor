<?php

namespace Tests\Feature\Api;

use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\MonitoringChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceMeasurementTest extends TestCase
{
    use RefreshDatabase;

    public function test_multi_channel_device_requires_channel_id_and_lists_valid_ids(): void
    {
        $device = Device::factory()->create();
        $bulb = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
        ]);
        $ac = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'AC',
            'ct_input' => 2,
        ]);

        $this->postJson(route('api.device.measurements'), [
            'power' => 100,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'ok' => false,
                'error' => 'invalid_request',
                'message' => 'channel_id is required when the device has multiple channels. Valid channel_id values: '.$bulb->id.', '.$ac->id.'.',
            ]);
    }

    public function test_unknown_channel_id_lists_valid_ids(): void
    {
        $device = Device::factory()->create();
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'ct_input' => 1,
        ]);

        $this->postJson(route('api.device.measurements'), [
            'channel_id' => 99999,
            'power' => 100,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'ok' => false,
                'error' => 'invalid_request',
                'message' => 'channel_id 99999 does not belong to this device. Valid channel_id values: '.$channel->id.'.',
            ]);
    }

    public function test_disabled_channel_returns_clear_422(): void
    {
        $device = Device::factory()->create();
        $disabled = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
            'enabled' => false,
        ]);
        $enabled = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'AC',
            'ct_input' => 2,
            'enabled' => true,
        ]);

        $this->postJson(route('api.device.measurements'), [
            'channel_id' => $disabled->id,
            'power' => 100,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'ok' => false,
                'error' => 'invalid_request',
                'message' => 'Channel '.$disabled->id.' (Bulb) is disabled. Valid channel_id values: '.$enabled->id.'.',
            ]);
    }

    public function test_power_only_energy_uses_device_measurement_interval(): void
    {
        $device = Device::factory()->create([
            'measurement_interval_seconds' => 30,
        ]);
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'ct_input' => 1,
        ]);

        $this->postJson(route('api.device.measurements'), [
            'channel_id' => $channel->id,
            'power' => 1200,
        ], [
            'X-Device-Token' => $device->device_token,
        ])->assertCreated();

        // kWh = (1200/1000) * (30/3600) = 0.01
        $daily = EnergyDaily::query()
            ->where('device_id', $device->id)
            ->where('channel_id', $channel->id)
            ->first();

        $this->assertNotNull($daily);
        $this->assertEqualsWithDelta(0.01, (float) $daily->energy_kwh, 0.000001);

        $device->refresh();
        $this->assertNotNull($device->last_seen_at);
        $this->assertTrue($device->isEffectivelyOnline());
    }

    public function test_device_is_offline_after_three_missed_intervals(): void
    {
        $device = Device::factory()->create([
            'measurement_interval_seconds' => 60,
            'last_seen_at' => now()->subSeconds(181),
        ]);

        $this->assertFalse($device->isEffectivelyOnline());
        $this->assertSame(180, $device->offlineAfterSeconds());

        $device->forceFill(['last_seen_at' => now()->subSeconds(179)])->save();
        $this->assertTrue($device->fresh()->isEffectivelyOnline());
    }

    public function test_single_channel_device_may_omit_channel_id(): void
    {
        $device = Device::factory()->create();
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'ct_input' => 1,
        ]);

        $this->postJson(route('api.device.measurements'), [
            'power' => 50,
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertCreated()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('measurements', [
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'power' => 50,
        ]);
    }

    public function test_config_exposes_device_measurement_interval(): void
    {
        $device = Device::factory()->create([
            'measurement_interval_seconds' => 45,
        ]);

        $this->getJson(route('api.device.config'), [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertOk()
            ->assertJsonPath('config.reporting.measurement_interval_seconds', 45);
    }
}
