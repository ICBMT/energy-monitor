<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Device;
use App\Models\User;
use App\Services\Devices\ManagesDeviceCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DeviceProvisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_can_view_provision_page(): void
    {
        $admin = User::factory()->create(['company_id' => null]);
        $unclaimed = app(ManagesDeviceCredentials::class)->provisionWithUuid('esp32-admin-view-1');

        $this->actingAs($admin)
            ->get(route('devices.provision'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('devices/provision')
                ->has('devices', 1)
                ->where('devices.0.device_uuid', $unclaimed['device']->device_uuid)
            );
    }

    public function test_company_user_cannot_view_or_provision(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);

        $this->actingAs($user)
            ->get(route('devices.provision'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('devices.provision.store'), [
                'mode' => 'single',
                'device_uuid' => 'esp32-blocked-company',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('devices', [
            'device_uuid' => 'esp32-blocked-company',
        ]);
    }

    public function test_platform_admin_can_provision_exact_uuid_and_sees_claim_code_once(): void
    {
        $admin = User::factory()->create(['company_id' => null]);

        $response = $this->actingAs($admin)
            ->post(route('devices.provision.store'), [
                'mode' => 'single',
                'device_uuid' => 'esp32-a4cb8fd9a204',
            ]);

        $response
            ->assertRedirect(route('devices.provision'))
            ->assertSessionHas('revealed_secret.type', 'claim_code')
            ->assertSessionHas('revealed_secret.value');

        $device = Device::query()->where('device_uuid', 'esp32-a4cb8fd9a204')->first();
        $this->assertNotNull($device);
        $this->assertFalse($device->isClaimed());
        $this->assertNull($device->company_id);
        $this->assertNull($device->site_id);
        $this->assertSame('unclaimed', $device->pairingStatus());

        $claimCode = session('revealed_secret.value');
        $this->assertSame($claimCode, $device->plainClaimCode());
        $this->assertDatabaseHas('device_credential_audits', [
            'device_id' => $device->id,
            'action' => 'provisioned',
            'user_id' => $admin->id,
        ]);
    }

    public function test_platform_admin_can_bulk_provision_by_count_and_get_csv(): void
    {
        $admin = User::factory()->create(['company_id' => null]);

        $this->actingAs($admin)
            ->post(route('devices.provision.store'), [
                'mode' => 'count',
                'count' => 3,
                'prefix' => 'batch',
            ])
            ->assertRedirect(route('devices.provision'))
            ->assertSessionHas('sticker_csv.filename')
            ->assertSessionHas('sticker_csv.content');

        $this->assertSame(3, Device::query()->whereNull('company_id')->count());
        $csv = session('sticker_csv.content');
        $this->assertIsString($csv);
        $this->assertStringContainsString('device_uuid', $csv);
        $this->assertStringContainsString('claim_code', $csv);
        $this->assertStringContainsString('qr_payload', $csv);
        $this->assertSame(3, Device::query()->where('device_uuid', 'like', 'batch-%')->count());
    }

    public function test_platform_admin_can_bulk_provision_from_uuid_list(): void
    {
        $admin = User::factory()->create(['company_id' => null]);

        $this->actingAs($admin)
            ->post(route('devices.provision.store'), [
                'mode' => 'uuids',
                'device_uuids' => "esp32-list-1\nesp32-list-2",
            ])
            ->assertRedirect(route('devices.provision'))
            ->assertSessionHas('sticker_csv.content');

        $this->assertDatabaseHas('devices', ['device_uuid' => 'esp32-list-1']);
        $this->assertDatabaseHas('devices', ['device_uuid' => 'esp32-list-2']);
        $this->assertDatabaseHas('device_credential_audits', [
            'action' => 'provisioned',
            'user_id' => $admin->id,
        ]);
    }

    public function test_duplicate_uuid_is_rejected(): void
    {
        $admin = User::factory()->create(['company_id' => null]);
        app(ManagesDeviceCredentials::class)->provisionWithUuid('esp32-duplicate');

        $this->actingAs($admin)
            ->post(route('devices.provision.store'), [
                'mode' => 'single',
                'device_uuid' => 'esp32-duplicate',
            ])
            ->assertSessionHasErrors('device_uuid');

        $this->assertSame(1, Device::query()->where('device_uuid', 'esp32-duplicate')->count());
    }

    public function test_bulk_uuid_list_rejects_existing_uuids(): void
    {
        $admin = User::factory()->create(['company_id' => null]);
        app(ManagesDeviceCredentials::class)->provisionWithUuid('esp32-already');

        $this->actingAs($admin)
            ->post(route('devices.provision.store'), [
                'mode' => 'uuids',
                'device_uuids' => "esp32-already\nesp32-new",
            ])
            ->assertSessionHasErrors('device_uuids');

        $this->assertDatabaseMissing('devices', ['device_uuid' => 'esp32-new']);
    }

    public function test_platform_admin_can_show_and_regenerate_unclaimed_claim_code(): void
    {
        $admin = User::factory()->create(['company_id' => null]);
        $provisioned = app(ManagesDeviceCredentials::class)->provisionWithUuid('esp32-reveal-me');
        $device = $provisioned['device'];
        $oldCode = $provisioned['claim_code'];

        $this->actingAs($admin)
            ->from(route('devices.provision'))
            ->post(route('devices.reveal-claim-code', $device))
            ->assertRedirect(route('devices.provision'))
            ->assertSessionHas('revealed_secret.value', $oldCode);

        $this->actingAs($admin)
            ->post(route('devices.regenerate-claim-code', $device))
            ->assertRedirect(route('devices.provision'))
            ->assertSessionHas('revealed_secret.type', 'claim_code');

        $device->refresh();
        $newCode = session('revealed_secret.value');
        $this->assertNotSame($oldCode, $newCode);
        $this->assertSame($newCode, $device->plainClaimCode());
    }

    public function test_company_user_cannot_manage_unclaimed_claim_codes(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = app(ManagesDeviceCredentials::class)->provisionWithUuid('esp32-no-touch')['device'];

        $this->actingAs($user)
            ->post(route('devices.reveal-claim-code', $device))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('devices.regenerate-claim-code', $device))
            ->assertForbidden();
    }

    public function test_provision_list_excludes_claimed_devices(): void
    {
        $admin = User::factory()->create(['company_id' => null]);
        app(ManagesDeviceCredentials::class)->provisionWithUuid('esp32-still-open');
        Device::factory()->create([
            'device_uuid' => 'esp32-already-claimed',
            'name' => 'Claimed meter',
        ]);

        $this->actingAs($admin)
            ->get(route('devices.provision'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('devices/provision')
                ->has('devices', 1)
                ->where('devices.0.device_uuid', 'esp32-still-open')
            );
    }
}
