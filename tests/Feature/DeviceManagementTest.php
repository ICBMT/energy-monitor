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
use App\Services\Devices\ManagesDeviceCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DeviceManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_view_company_devices(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create([
            'company_id' => $company->id,
            'name' => 'Acme Meter',
        ]);
        $device->site->update(['company_id' => $company->id]);

        $this->actingAs($user)
            ->get(route('devices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('devices/index')
                ->has('devices', 1)
                ->where('devices.0.device_uuid', $device->device_uuid)
                ->where('devices.0.name', 'Acme Meter')
            );
    }

    public function test_regenerate_token_keeps_old_token_valid_during_grace(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create(['company_id' => $company->id]);
        $device->site->update(['company_id' => $company->id]);
        $oldToken = $device->plainDeviceToken();

        $this->actingAs($user)
            ->post(route('devices.regenerate-token', $device))
            ->assertRedirect(route('devices.show', $device));

        $device->refresh();
        $this->assertNotSame($oldToken, $device->plainDeviceToken());
        $this->assertTrue($device->hasPendingRotation());

        $this->postJson(route('api.device.heartbeat'), [], [
            'X-Device-Token' => $oldToken,
        ])->assertOk();
    }

    public function test_cross_company_device_access_is_blocked(): void
    {
        $acme = Company::factory()->create(['name' => 'Acme']);
        $globex = Company::factory()->create(['name' => 'Globex']);
        $acmeUser = User::factory()->create(['company_id' => $acme->id]);
        $globexDevice = Device::factory()->create(['company_id' => $globex->id]);
        $globexDevice->site->update(['company_id' => $globex->id]);
        $globexSite = Site::factory()->create(['company_id' => $globex->id]);
        $provisioned = app(ManagesDeviceCredentials::class)->provisionOne();

        $this->actingAs($acmeUser)
            ->get(route('devices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('devices', 0));

        $this->actingAs($acmeUser)
            ->post(route('devices.claim'), [
                'claim_code' => $provisioned['claim_code'],
                'name' => 'Should fail',
                'site_id' => $globexSite->id,
            ])
            ->assertForbidden();

        $this->actingAs($acmeUser)
            ->post(route('devices.regenerate-token', $globexDevice))
            ->assertForbidden();
    }

    public function test_clearing_device_data_removes_readings_but_keeps_channels(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create([
            'company_id' => $company->id,
            'name' => 'Clearable Meter',
        ]);
        $device->site->update(['company_id' => $company->id]);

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
            'recorded_at' => now()->subDay()->setTime(10, 0),
        ]);

        EnergyHourly::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->subDay()->toDateString(),
            'hour' => 10,
            'avg_power' => 450,
            'max_power' => 450,
            'energy_kwh' => 0.0075,
        ]);

        EnergyDaily::query()->create([
            'device_id' => $device->id,
            'channel_id' => $channel->id,
            'date' => now()->subDay()->toDateString(),
            'energy_kwh' => 0.0075,
            'peak_power' => 450,
            'avg_power' => 450,
        ]);

        $this->actingAs($user)
            ->delete(route('devices.clear-data', $device))
            ->assertRedirect();

        $this->assertDatabaseMissing('measurements', ['device_id' => $device->id]);
        $this->assertDatabaseMissing('energy_hourly', ['device_id' => $device->id]);
        $this->assertDatabaseMissing('energy_daily', ['device_id' => $device->id]);
        $this->assertDatabaseHas('monitoring_channels', [
            'id' => $channel->id,
            'device_id' => $device->id,
        ]);
        $this->assertDatabaseHas('devices', [
            'id' => $device->id,
            'company_id' => $company->id,
        ]);
    }
}
