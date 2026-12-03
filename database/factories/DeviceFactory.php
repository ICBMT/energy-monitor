<?php

namespace Database\Factories;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
{
    protected $model = Device::class;

    public function definition(): array
    {
        $token = Device::generateToken();
        $claimCode = Device::generateClaimCode();
        $site = Site::factory();

        return [
            'company_id' => null,
            'site_id' => $site,
            'device_uuid' => Device::generateUuid(),
            'claim_code_hash' => Device::hashSecret($claimCode),
            'claim_code_encrypted' => $claimCode,
            'device_token' => $token,
            'device_token_hash' => Device::hashSecret($token),
            'name' => 'ESP32 '.fake()->bothify('##??'),
            'status' => DeviceStatus::Offline,
            'firmware_version' => '1.0.0',
            'last_seen_at' => null,
            'wifi_rssi' => null,
            'measurement_interval_seconds' => Device::DEFAULT_MEASUREMENT_INTERVAL_SECONDS,
            'token_delivered_at' => now(),
            'claimed_at' => now(),
            'is_released' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Device $device): void {
            if ($device->site_id && $device->company_id === null) {
                $device->loadMissing('site');
                $device->forceFill([
                    'company_id' => $device->site?->company_id,
                ])->save();
            }
        });
    }

    public function unclaimed(): static
    {
        return $this->state(fn () => [
            'company_id' => null,
            'site_id' => null,
            'name' => null,
            'claimed_at' => null,
            'token_delivered_at' => null,
            'claimed_by_user_id' => null,
            'is_released' => false,
        ]);
    }
}
