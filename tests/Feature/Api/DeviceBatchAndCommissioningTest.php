<?php

namespace Tests\Feature\Api;

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\EnergyDaily;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceBatchAndCommissioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_stores_every_reading_and_is_idempotent(): void
    {
        $device = Device::factory()->create();
        $one = MonitoringChannel::factory()->create(['device_id' => $device->id, 'ct_input' => 1]);
        $two = MonitoringChannel::factory()->create(['device_id' => $device->id, 'ct_input' => 2]);

        $payload = [
            'batch_id' => 'meter-1',
            'voltage' => 230,
            'readings' => [
                ['ct_input' => 1, 'current' => 1, 'power' => 230, 'energy_wh' => 3.8],
                ['ct_input' => 2, 'current' => 0.5, 'power' => 115],
            ],
        ];

        $this->postJson(route('api.device.measurements.batch'), $payload, [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertCreated()
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('batch_id', 'meter-1')
            ->assertJsonCount(2, 'measurements');

        $this->assertSame(2, Measurement::query()->where('device_id', $device->id)->count());

        $daily = EnergyDaily::query()
            ->where('device_id', $device->id)
            ->where('channel_id', $one->id)
            ->first();
        $this->assertNotNull($daily);
        $this->assertEqualsWithDelta(0.0038, (float) $daily->energy_kwh, 0.000001);

        // The second CT sent power only: energy is estimated from the reporting interval.
        $estimated = EnergyDaily::query()
            ->where('device_id', $device->id)
            ->where('channel_id', $two->id)
            ->first();
        $this->assertNotNull($estimated);
        $this->assertEqualsWithDelta((115 / 1000) * (60 / 3600), (float) $estimated->energy_kwh, 0.000001);

        // Replaying the same batch id must not store anything twice.
        $this->postJson(route('api.device.measurements.batch'), $payload, [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonCount(2, 'measurements');

        $this->assertSame(2, Measurement::query()->where('device_id', $device->id)->count());

        $device->refresh();
        $this->assertNotNull($device->last_seen_at);
    }

    public function test_batch_rejects_two_readings_for_one_channel(): void
    {
        $device = Device::factory()->create();
        MonitoringChannel::factory()->create(['device_id' => $device->id, 'ct_input' => 1]);

        $this->postJson(route('api.device.measurements.batch'), [
            'batch_id' => 'meter-2',
            'readings' => [
                ['ct_input' => 1, 'power' => 100],
                ['ct_input' => 1, 'power' => 200],
            ],
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertJson([
                'ok' => false,
                'error' => 'invalid_request',
            ]);

        $this->assertSame(0, Measurement::query()->where('device_id', $device->id)->count());
    }

    public function test_batch_rejects_an_unmapped_ct_input(): void
    {
        $device = Device::factory()->create();
        MonitoringChannel::factory()->create(['device_id' => $device->id, 'ct_input' => 1]);

        $this->postJson(route('api.device.measurements.batch'), [
            'batch_id' => 'meter-3',
            'readings' => [
                ['ct_input' => 1, 'power' => 100],
                ['ct_input' => 5, 'power' => 200],
            ],
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertJson([
                'ok' => false,
                'error' => 'invalid_request',
            ]);

        $this->assertSame(0, Measurement::query()->where('device_id', $device->id)->count());
    }

    public function test_batch_rejects_a_timestamp_far_in_the_future(): void
    {
        $device = Device::factory()->create();
        MonitoringChannel::factory()->create(['device_id' => $device->id, 'ct_input' => 1]);

        $this->postJson(route('api.device.measurements.batch'), [
            'batch_id' => 'meter-4',
            'recorded_at' => now()->addHour()->toIso8601String(),
            'readings' => [
                ['ct_input' => 1, 'power' => 100],
            ],
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertUnprocessable()
            ->assertJson([
                'ok' => false,
                'error' => 'validation_failed',
            ]);
    }

    public function test_channel_sync_creates_only_the_missing_channels(): void
    {
        $device = Device::factory()->create();
        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Workshop',
            'ct_input' => 1,
        ]);

        $this->postJson(route('api.device.channels.sync'), [
            'ct_inputs' => [1, 2, 3],
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertOk()
            ->assertJsonCount(3, 'channels')
            ->assertJsonCount(2, 'created');

        $this->assertDatabaseHas('monitoring_channels', [
            'device_id' => $device->id,
            'name' => 'Workshop',
            'ct_input' => 1,
        ]);
        $this->assertDatabaseHas('monitoring_channels', [
            'device_id' => $device->id,
            'name' => 'CT 2',
            'ct_input' => 2,
        ]);

        $this->postJson(route('api.device.channels.sync'), [
            'ct_inputs' => [1, 2, 3],
        ], [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertOk()
            ->assertJsonCount(0, 'created');

        $this->assertSame(3, MonitoringChannel::query()->where('device_id', $device->id)->count());
    }

    public function test_commissioning_snapshot_is_stored_on_the_device(): void
    {
        $device = Device::factory()->create();

        $this->postJson(route('api.device.commissioning'), [
            'clip' => true,
            'mains' => true,
            'firmware' => [
                'label' => 'esp32-9ct',
                'voltage_pin' => 4,
                'ct_count' => 9,
                'allowed_pins' => [1, 2, 3, 5, 6, 7, 8, 9, 10],
            ],
            'pins' => [
                ['ct' => 1, 'pin' => 1],
                ['ct' => 2, 'pin' => 0],
            ],
            'calibration' => [
                'voltage' => 1.087,
                'channels' => [
                    ['ct' => 1, 'pin' => 1, 'a_per_mv' => 0.123, 'zero_offset' => 0.0012],
                ],
            ],
            'raw' => [
                ['ct' => 1, 'pin' => 1, 'level_mv' => 1650, 'ac_mv' => 24.5, 'cov_zero' => 42.43, 'noise' => 0.05, 'connected' => true, 'load' => true],
            ],
        ], [
            'X-Device-Token' => $device->device_token,
        ])->assertOk()->assertJsonPath('ok', true);

        $device->refresh();
        $this->assertNotNull($device->commissioning_at);
        $this->assertTrue($device->commissioning_snapshot['clip']);
        $this->assertSame(1, $device->commissioning_snapshot['pins'][0]['pin']);
        $this->assertSame(0, $device->commissioning_snapshot['pins'][1]['pin']);
        $this->assertSame(0.123, $device->commissioning_snapshot['calibration']['channels'][0]['a_per_mv']);
        $this->assertTrue($device->commissioning_snapshot['raw'][0]['connected']);
    }

    public function test_bridge_picks_up_a_queued_command_and_reports_its_result(): void
    {
        $device = Device::factory()->create();
        $user = User::factory()->create(['company_id' => $device->company_id]);

        $this->actingAs($user)
            ->post(route('devices.commands.store', $device), [
                'type' => 'pin',
                'ct' => 5,
                'gpio' => 8,
            ])
            ->assertSessionHasNoErrors();

        $command = DeviceCommand::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('pending', $command->status);
        $this->assertSame(['ct' => 5, 'gpio' => 8], $command->payload);

        $this->getJson(route('api.device.commands.index'), [
            'X-Device-Token' => $device->device_token,
        ])
            ->assertOk()
            ->assertJsonCount(1, 'commands')
            ->assertJsonPath('commands.0.id', $command->id)
            ->assertJsonPath('commands.0.type', 'pin')
            ->assertJsonPath('commands.0.payload.gpio', 8);

        // The bridge ran it and reports what the meter answered.
        $this->postJson(route('api.device.commands.result', $command), [
            'status' => 'completed',
            'output' => ['CT5 -> GPIO8'],
        ], [
            'X-Device-Token' => $device->device_token,
        ])->assertOk();

        $command->refresh();
        $this->assertSame('completed', $command->status);
        $this->assertSame(['CT5 -> GPIO8'], $command->output);

        // Nothing else is waiting, and the result cannot be overwritten.
        $this->getJson(route('api.device.commands.index'), [
            'X-Device-Token' => $device->device_token,
        ])->assertOk()->assertJsonCount(0, 'commands');

        $this->postJson(route('api.device.commands.result', $command), [
            'status' => 'failed',
        ], [
            'X-Device-Token' => $device->device_token,
        ])->assertStatus(409);
    }

    public function test_a_command_cannot_be_reported_by_another_device(): void
    {
        $device = Device::factory()->create();
        $other = Device::factory()->create();
        $command = DeviceCommand::query()->create([
            'device_id' => $device->id,
            'user_id' => null,
            'type' => 'pins',
            'payload' => null,
            'status' => DeviceCommand::STATUS_PENDING,
            'requested_at' => now(),
            'expires_at' => now()->addSeconds(DeviceCommand::TTL_SECONDS),
        ]);

        $this->postJson(route('api.device.commands.result', $command), [
            'status' => 'completed',
        ], [
            'X-Device-Token' => $other->device_token,
        ])->assertNotFound();
    }

    public function test_panel_rejects_a_pin_the_meter_does_not_allow(): void
    {
        $device = Device::factory()->create();
        $user = User::factory()->create(['company_id' => $device->company_id]);

        $this->actingAs($user)
            ->post(route('devices.commands.store', $device), [
                'type' => 'pin',
                'ct' => 1,
                'gpio' => 4, // the voltage pin
            ])
            ->assertSessionHasErrors('gpio');

        $this->assertSame(0, DeviceCommand::query()->where('device_id', $device->id)->count());
    }
}
