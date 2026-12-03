<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceCredentialAudit;
use App\Models\MonitoringChannel;
use App\Models\Site;
use App\Models\User;
use App\Services\Devices\ManagesDeviceCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DeviceClaimAndActivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_provision_command_creates_unclaimed_devices_and_csv(): void
    {
        Artisan::call('devices:provision', [
            'count' => 2,
            '--prefix' => 'test',
            '--path' => 'device-stickers/test.csv',
        ]);

        $this->assertSame(2, Device::query()->whereNull('company_id')->count());
        $device = Device::query()->first();
        $this->assertNotNull($device);
        $this->assertNull($device->site_id);
        $this->assertSame(10, strlen($device->plainClaimCode()));
        $this->assertGreaterThanOrEqual(40, strlen($device->plainDeviceToken()));
        $this->assertTrue(
            Storage::disk('local')->exists('device-stickers/test.csv'),
        );
        $csv = Storage::disk('local')->get('device-stickers/test.csv');
        $this->assertStringContainsString('device_uuid,claim_code,qr_payload', str_replace('"', '', $csv));
    }

    public function test_provision_command_accepts_uuid_list(): void
    {
        Artisan::call('devices:provision', [
            '--uuids' => 'esp32-bulk-a,esp32-bulk-b',
            '--path' => 'device-stickers/uuids.csv',
        ]);

        $this->assertDatabaseHas('devices', ['device_uuid' => 'esp32-bulk-a']);
        $this->assertDatabaseHas('devices', ['device_uuid' => 'esp32-bulk-b']);
        $this->assertTrue(Storage::disk('local')->exists('device-stickers/uuids.csv'));
    }

    public function test_customer_can_claim_device_with_valid_code(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $site = Site::factory()->create(['company_id' => $company->id]);
        $provisioned = app(ManagesDeviceCredentials::class)->provisionOne();
        $device = $provisioned['device'];
        $claimCode = $provisioned['claim_code'];

        $this->actingAs($user)
            ->post(route('devices.claim'), [
                'claim_code' => $claimCode,
                'name' => 'Kitchen meter',
                'site_id' => $site->id,
            ])
            ->assertRedirect(route('devices.show', $device));

        $device->refresh();
        $this->assertTrue($device->isClaimed());
        $this->assertSame('Kitchen meter', $device->name);
        $this->assertNull($device->token_delivered_at);
        $this->assertDatabaseHas('device_credential_audits', [
            'device_id' => $device->id,
            'action' => 'claimed',
            'user_id' => $user->id,
        ]);
    }

    public function test_claim_rejects_wrong_code_with_generic_error(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $site = Site::factory()->create(['company_id' => $company->id]);
        app(ManagesDeviceCredentials::class)->provisionOne();

        $this->actingAs($user)
            ->from(route('devices.index'))
            ->post(route('devices.claim'), [
                'claim_code' => 'ZZZZZZZZZZ',
                'name' => 'Nope',
                'site_id' => $site->id,
            ])
            ->assertRedirect(route('devices.index'))
            ->assertSessionHasErrors('claim_code');
    }

    public function test_cross_company_claim_into_foreign_site_is_blocked(): void
    {
        $acme = Company::factory()->create();
        $globex = Company::factory()->create();
        $acmeUser = User::factory()->create(['company_id' => $acme->id]);
        $globexSite = Site::factory()->create(['company_id' => $globex->id]);
        $provisioned = app(ManagesDeviceCredentials::class)->provisionOne();

        $this->actingAs($acmeUser)
            ->post(route('devices.claim'), [
                'claim_code' => $provisioned['claim_code'],
                'name' => 'Stolen',
                'site_id' => $globexSite->id,
            ])
            ->assertForbidden();
    }

    public function test_activation_pending_then_delivers_token_once_then_409(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $site = Site::factory()->create(['company_id' => $company->id]);
        $provisioned = app(ManagesDeviceCredentials::class)->provisionOne();
        $device = $provisioned['device'];
        $claimCode = $provisioned['claim_code'];
        $token = $provisioned['device_token'];

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $device->device_uuid,
            'claim_code' => $claimCode,
        ])->assertStatus(202)->assertJson([
            'ok' => true,
            'status' => 'pending',
        ]);

        app(ManagesDeviceCredentials::class)->claim($claimCode, 'Lab', $site, $user, request());

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $device->device_uuid,
            'claim_code' => $claimCode,
        ])->assertOk()->assertJson([
            'ok' => true,
            'status' => 'claimed',
            'device_token' => $token,
        ]);

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $device->device_uuid,
            'claim_code' => $claimCode,
        ])->assertStatus(409)->assertJson([
            'status' => 'already_activated',
        ]);
    }

    public function test_activate_unknown_device_returns_generic_404(): void
    {
        $this->postJson(route('api.device.activate'), [
            'device_uuid' => 'missing-uuid',
            'claim_code' => 'ABCDEFGHIJ',
        ])->assertNotFound()->assertJson([
            'ok' => false,
            'error' => 'not_found',
        ]);
    }

    public function test_activate_requires_the_claim_code_of_the_device(): void
    {
        $provisioned = app(ManagesDeviceCredentials::class)->provisionOne();
        $uuid = $provisioned['device']->device_uuid;

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $uuid,
        ])->assertUnprocessable()->assertJson([
            'ok' => false,
            'error' => 'validation_failed',
        ]);

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $uuid,
            'claim_code' => 'IGNOREDCODE',
        ])->assertForbidden()->assertJson([
            'ok' => false,
            'error' => 'invalid_claim_code',
        ]);

        // Whitespace and lower case are accepted.
        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $uuid,
            'claim_code' => ' '.strtolower($provisioned['claim_code']).' ',
        ])->assertStatus(202)->assertJson([
            'status' => 'pending',
        ]);
    }

    public function test_activate_does_not_deliver_the_token_to_a_wrong_claim_code(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $site = Site::factory()->create(['company_id' => $company->id]);
        $provisioned = app(ManagesDeviceCredentials::class)->provisionOne();
        $device = $provisioned['device'];

        app(ManagesDeviceCredentials::class)->claim($provisioned['claim_code'], 'Lab', $site, $user, request());

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $device->device_uuid,
            'claim_code' => 'WRONGCODE1',
        ])->assertForbidden();

        $device->refresh();
        $this->assertNull($device->token_delivered_at);

        $this->postJson(route('api.device.activate'), [
            'device_uuid' => $device->device_uuid,
            'claim_code' => $provisioned['claim_code'],
        ])->assertOk()->assertJsonPath('device_token', $provisioned['device_token']);
    }

    public function test_token_rotation_grace_period_and_pickup(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create();
        $device->forceFill(['company_id' => $company->id])->save();
        $oldToken = $device->plainDeviceToken();

        $result = app(ManagesDeviceCredentials::class)->regenerateToken($device, $user, request());
        $newToken = $result['token'];
        $device->refresh();

        $this->assertTrue($device->hasPendingRotation());

        $this->getJson(route('api.device.config'), [
            'X-Device-Token' => $oldToken,
        ])->assertOk()
            ->assertJsonPath('config.credentials_status', 'rotation_pending')
            ->assertJsonPath('config.device_credentials.new_device_token', $newToken)
            ->assertJsonPath('config.device_credentials.rotation_id', $result['rotation_id']);

        $this->postJson(route('api.device.heartbeat'), [], [
            'X-Device-Token' => $newToken,
        ])->assertOk();

        $device->refresh();
        $this->assertFalse($device->hasPendingRotation());
        $this->assertSame('ok', $device->credentialsStatus());

        $this->getJson(route('api.device.config'), [
            'X-Device-Token' => $oldToken,
        ])->assertUnauthorized();
    }

    public function test_release_device_returns_device_released_for_old_token(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create(['company_id' => $company->id]);
        $token = $device->plainDeviceToken();

        $this->actingAs($user)
            ->post(route('devices.release', $device))
            ->assertRedirect(route('devices.index'));

        $device->refresh();
        $this->assertTrue($device->is_released);
        $this->assertNull($device->company_id);

        $this->getJson(route('api.device.config'), [
            'X-Device-Token' => $token,
        ])->assertUnauthorized()
            ->assertJsonPath('error', 'device_released');
    }

    public function test_release_removes_channels_and_hides_device_from_panel_lists(): void
    {
        $company = Company::factory()->create();
        $admin = User::factory()->create(['company_id' => null]);
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create([
            'company_id' => $company->id,
            'name' => 'Workshop meter',
        ]);
        $channel = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Main',
        ]);

        $this->actingAs($user)
            ->post(route('devices.release', $device))
            ->assertRedirect(route('devices.index'));

        $this->assertDatabaseMissing('monitoring_channels', ['id' => $channel->id]);

        $this->actingAs($admin)
            ->get(route('channels.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('channels/index')
                ->where('devices', [])
                ->where('device', null)
                ->where('channels', [])
            );

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('dashboard/index')
                ->where('devices', [])
            );
    }

    public function test_regenerate_claim_code_invalidates_old_code_and_writes_audit(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create(['company_id' => $company->id]);
        $oldCode = $device->plainClaimCode();

        $this->actingAs($user)
            ->post(route('devices.regenerate-claim-code', $device))
            ->assertRedirect(route('devices.show', $device))
            ->assertSessionHas('revealed_secret');

        $device->refresh();
        $this->assertNotSame($oldCode, $device->plainClaimCode());
        $this->assertNull($device->token_delivered_at);
        $this->assertTrue(
            DeviceCredentialAudit::query()
                ->where('device_id', $device->id)
                ->where('action', 'regenerated_claim_code')
                ->exists(),
        );
    }

    public function test_reveal_actions_write_audit_entries(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $device = Device::factory()->create(['company_id' => $company->id]);

        $this->actingAs($user)
            ->post(route('devices.reveal-claim-code', $device))
            ->assertRedirect()
            ->assertSessionHas('revealed_secret.value', $device->plainClaimCode());

        $this->actingAs($user)
            ->post(route('devices.reveal-token', $device))
            ->assertRedirect()
            ->assertSessionHas('revealed_secret.value', $device->plainDeviceToken());

        $this->assertDatabaseHas('device_credential_audits', [
            'device_id' => $device->id,
            'action' => 'revealed_claim_code',
        ]);
        $this->assertDatabaseHas('device_credential_audits', [
            'device_id' => $device->id,
            'action' => 'revealed_device_token',
        ]);
    }

    public function test_claim_is_rate_limited_per_user(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        $site = Site::factory()->create(['company_id' => $company->id]);
        RateLimiter::clear('device-claim:user:'.$user->id);
        RateLimiter::clear('device-claim:ip:127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)
                ->post(route('devices.claim'), [
                    'claim_code' => 'BADCODE'.$i.'XX',
                    'name' => 'X',
                    'site_id' => $site->id,
                ]);
        }

        $this->actingAs($user)
            ->from(route('devices.index'))
            ->post(route('devices.claim'), [
                'claim_code' => 'BADCODEZZZZ',
                'name' => 'X',
                'site_id' => $site->id,
            ])
            ->assertSessionHasErrors('claim_code');
    }

    public function test_cross_company_cannot_manage_foreign_device(): void
    {
        $acme = Company::factory()->create();
        $globex = Company::factory()->create();
        $acmeUser = User::factory()->create(['company_id' => $acme->id]);
        $device = Device::factory()->create(['company_id' => $globex->id]);
        $device->site->update(['company_id' => $globex->id]);

        $this->actingAs($acmeUser)
            ->post(route('devices.regenerate-token', $device))
            ->assertForbidden();
    }
}
