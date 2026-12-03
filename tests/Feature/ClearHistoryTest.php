<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClearHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_clear_history(): void
    {
        $this->delete(route('history.destroy'), ['range' => 'today'])
            ->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_clear_todays_history(): void
    {
        $user = User::factory()->create();
        [$device, $channel] = $this->seedDeviceWithReadings();

        $this->actingAs($user)
            ->delete(route('history.destroy'), ['range' => 'today'])
            ->assertRedirect(route('history', ['range' => 'today']));

        $this->assertDatabaseMissing('measurements', [
            'device_id' => $device->id,
            'channel_id' => $channel->id,
        ]);

        $this->assertDatabaseMissing('energy_hourly', [
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->toDateString(),
        ]);

        $this->assertDatabaseMissing('energy_daily', [
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->toDateString(),
        ]);
    }

    public function test_clearing_yesterday_keeps_todays_readings(): void
    {
        $user = User::factory()->create();
        [$device, $channel] = $this->seedDeviceWithReadings();

        $yesterday = Measurement::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'voltage' => 230,
            'current' => 1,
            'power' => 230,
            'power_factor' => 0.95,
            'energy_wh' => 4,
            'recorded_at' => now()->subDay()->setTime(12, 0),
        ]);

        EnergyDaily::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->subDay()->toDateString(),
            'energy_kwh' => 0.1,
            'peak_power' => 230,
            'avg_power' => 230,
        ]);

        $this->actingAs($user)
            ->delete(route('history.destroy'), ['range' => 'yesterday'])
            ->assertRedirect(route('history', ['range' => 'yesterday']));

        $this->assertDatabaseMissing('measurements', ['id' => $yesterday->id]);
        $this->assertTrue(
            Measurement::query()
                ->where('device_id', $device->id)
                ->whereDate('recorded_at', now()->toDateString())
                ->exists(),
        );
        $this->assertFalse(
            EnergyDaily::query()
                ->where('device_id', $device->id)
                ->whereDate('date', now()->subDay()->toDateString())
                ->exists(),
        );
        $this->assertTrue(
            EnergyDaily::query()
                ->where('device_id', $device->id)
                ->whereDate('date', now()->toDateString())
                ->exists(),
        );
    }

    /**
     * @return array{0: Device, 1: MonitoringChannel}
     */
    private function seedDeviceWithReadings(): array
    {
        $site = Site::query()->create([
            'company_id' => Company::query()->create(['name' => 'Test Co'])->id,
            'name' => 'Test Site',
            'timezone' => 'UTC',
        ]);

        $device = Device::factory()->create([
            'site_id' => $site->id,
            'company_id' => $site->company_id,
            'device_uuid' => 'test-device-001',
            'name' => 'Test Meter',
            'status' => 'online',
        ]);

        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Main',
            'ct_input' => 1,
            'type' => 'ac_power',
            'ct_ratio' => 100,
            'calibration_factor' => 1,
            'enabled' => true,
        ]);

        Measurement::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'voltage' => 231,
            'current' => 2,
            'power' => 450,
            'power_factor' => 0.96,
            'energy_wh' => 7.5,
            'recorded_at' => now()->setTime(10, 0),
        ]);

        EnergyHourly::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->toDateString(),
            'hour' => 10,
            'avg_power' => 450,
            'max_power' => 450,
            'energy_kwh' => 0.0075,
        ]);

        EnergyDaily::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->toDateString(),
            'energy_kwh' => 0.0075,
            'peak_power' => 450,
            'avg_power' => 450,
        ]);

        return [$device, $channel];
    }
}
