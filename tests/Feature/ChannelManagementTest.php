<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Device;
use App\Models\MonitoringChannel;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChannelManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_create_a_channel(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);

        $this->actingAs($user)
            ->post(route('channels.store'), [
                'device_id' => $device->id,
                'name' => "Mom's room AC",
                'ct_input' => 1,
                'enabled' => true,
            ])
            ->assertRedirect(route('channels.index', ['device' => $device->device_uuid]));

        $this->assertDatabaseHas('monitoring_channels', [
            'device_id' => $device->id,
            'name' => "Mom's room AC",
            'ct_input' => 1,
            'enabled' => true,
        ]);
    }

    public function test_duplicate_ct_input_on_same_device_is_rejected(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);

        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
        ]);

        $this->actingAs($user)
            ->from(route('channels.index', ['device' => $device->device_uuid]))
            ->post(route('channels.store'), [
                'device_id' => $device->id,
                'name' => 'AC',
                'ct_input' => 1,
                'enabled' => true,
            ])
            ->assertRedirect(route('channels.index', ['device' => $device->device_uuid]))
            ->assertSessionHasErrors('ct_input');

        $this->assertSame(1, MonitoringChannel::query()->where('device_id', $device->id)->count());
    }

    public function test_every_ct_input_from_one_to_nine_can_be_assigned(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);

        foreach (MonitoringChannel::ctInputs() as $ctInput) {
            $this->actingAs($user)
                ->post(route('channels.store'), [
                    'device_id' => $device->id,
                    'name' => 'Channel '.$ctInput,
                    'ct_input' => $ctInput,
                    'enabled' => true,
                ])
                ->assertRedirect(route('channels.index', ['device' => $device->device_uuid]));

            $this->assertDatabaseHas('monitoring_channels', [
                'device_id' => $device->id,
                'name' => 'Channel '.$ctInput,
                'ct_input' => $ctInput,
            ]);
        }

        $this->assertSame(9, MonitoringChannel::query()->where('device_id', $device->id)->count());
    }

    public function test_ct_input_outside_the_supported_range_is_rejected(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);

        foreach ([0, 10] as $ctInput) {
            $this->actingAs($user)
                ->from(route('channels.index', ['device' => $device->device_uuid]))
                ->post(route('channels.store'), [
                    'device_id' => $device->id,
                    'name' => 'Out of range '.$ctInput,
                    'ct_input' => $ctInput,
                    'enabled' => true,
                ])
                ->assertRedirect(route('channels.index', ['device' => $device->device_uuid]))
                ->assertSessionHasErrors('ct_input');
        }

        $this->assertSame(0, MonitoringChannel::query()->where('device_id', $device->id)->count());
    }

    public function test_user_can_move_a_channel_to_a_higher_ct_input(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
        ]);

        $this->actingAs($user)
            ->patch(route('channels.update', $channel), [
                'name' => 'Bulb',
                'ct_input' => 9,
                'enabled' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('monitoring_channels', [
            'id' => $channel->id,
            'ct_input' => 9,
        ]);
    }

    public function test_user_can_update_channel_name_and_ct_input(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
        ]);

        $this->actingAs($user)
            ->patch(route('channels.update', $channel), [
                'name' => 'Hall light',
                'ct_input' => 2,
                'enabled' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('monitoring_channels', [
            'id' => $channel->id,
            'name' => 'Hall light',
            'ct_input' => 2,
        ]);
    }

    public function test_cross_company_channel_access_is_blocked(): void
    {
        $acme = Company::factory()->create(['name' => 'Acme']);
        $globex = Company::factory()->create(['name' => 'Globex']);
        $acmeUser = User::factory()->create(['company_id' => $acme->id]);
        $globexDevice = $this->deviceForCompany($globex, 'esp32-globex-0001');
        $globexChannel = MonitoringChannel::factory()->create([
            'device_id' => $globexDevice->id,
            'name' => 'Foreign',
            'ct_input' => 1,
        ]);

        $this->actingAs($acmeUser)
            ->post(route('channels.store'), [
                'device_id' => $globexDevice->id,
                'name' => 'Should fail',
                'ct_input' => 2,
                'enabled' => true,
            ])
            ->assertForbidden();

        $this->actingAs($acmeUser)
            ->patch(route('channels.update', $globexChannel), [
                'name' => 'Hacked',
                'ct_input' => 2,
                'enabled' => true,
            ])
            ->assertForbidden();

        $this->actingAs($acmeUser)
            ->delete(route('channels.destroy', $globexChannel))
            ->assertForbidden();

        $this->assertDatabaseHas('monitoring_channels', [
            'id' => $globexChannel->id,
            'name' => 'Foreign',
        ]);
    }

    public function test_user_can_delete_own_channel(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = $this->deviceForCompany($company);
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Temp',
            'ct_input' => 1,
        ]);

        $this->actingAs($user)
            ->delete(route('channels.destroy', $channel))
            ->assertRedirect(route('channels.index', ['device' => $device->device_uuid]));

        $this->assertDatabaseMissing('monitoring_channels', ['id' => $channel->id]);
    }

    private function deviceForCompany(Company $company, string $uuid = 'esp32-acme-0001'): Device
    {
        $site = Site::factory()->create([
            'company_id' => $company->id,
            'name' => 'Main Site '.$company->id,
        ]);

        return Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => $uuid,
            'name' => 'ESP32 '.$company->name,
        ]);
    }
}
