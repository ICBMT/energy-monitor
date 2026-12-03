<?php

namespace App\Services\Devices;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ManagesDeviceCredentials
{
    public function __construct(
        private readonly RecordsDeviceCredentialAudit $audit,
    ) {}

    /**
     * @return array{device: Device, claim_code: string, device_token: string}
     */
    public function provisionOne(
        ?string $uuidPrefix = null,
        ?User $user = null,
        ?Request $request = null,
    ): array {
        $uuid = $uuidPrefix
            ? trim($uuidPrefix, '-').'-'.Str::lower(Str::random(8))
            : Device::generateUuid();

        while (Device::query()->where('device_uuid', $uuid)->exists()) {
            $uuid = $uuidPrefix
                ? trim($uuidPrefix, '-').'-'.Str::lower(Str::random(8))
                : Device::generateUuid();
        }

        return $this->provisionWithUuid($uuid, $user, $request);
    }

    /**
     * @return array{device: Device, claim_code: string, device_token: string}
     */
    public function provisionWithUuid(string $deviceUuid, ?User $user = null, ?Request $request = null): array
    {
        $uuid = trim($deviceUuid);
        $claimCode = Device::generateUniqueClaimCode();
        $token = Device::generateToken();

        $device = new Device([
            'device_uuid' => $uuid,
            'name' => null,
            'site_id' => null,
            'company_id' => null,
            'status' => DeviceStatus::Offline,
            'measurement_interval_seconds' => Device::DEFAULT_MEASUREMENT_INTERVAL_SECONDS,
            'is_released' => false,
        ]);
        $device->assignClaimCode($claimCode);
        $device->assignDeviceToken($token);
        $device->save();

        if ($user !== null) {
            $this->audit->handle($device, 'provisioned', $user, $request, [
                'device_uuid' => $uuid,
            ]);
        }

        return [
            'device' => $device,
            'claim_code' => $claimCode,
            'device_token' => $token,
        ];
    }

    public function claim(
        string $claimCode,
        string $name,
        Site $site,
        User $user,
        Request $request,
    ): Device {
        $normalized = Device::normalizeClaimCode($claimCode);
        $hash = Device::hashSecret($normalized);

        $device = Device::query()->where('claim_code_hash', $hash)->first();

        if ($device === null || $device->isClaimed()) {
            throw new HttpException(422, 'We could not claim a device with that code. Check the sticker and try again.');
        }

        if ($user->company_id !== null && (int) $user->company_id !== (int) $site->company_id) {
            throw new HttpException(403, 'You can only claim devices into your own company.');
        }

        return DB::transaction(function () use ($device, $name, $site, $user, $request) {
            $device->forceFill([
                'company_id' => $site->company_id,
                'site_id' => $site->id,
                'name' => $name,
                'claimed_at' => now(),
                'claimed_by_user_id' => $user->id,
                'released_at' => null,
                'is_released' => false,
                'token_delivered_at' => null,
            ])->save();

            $this->audit->handle($device, 'claimed', $user, $request, [
                'site_id' => $site->id,
                'company_id' => $site->company_id,
            ]);

            return $device->fresh(['site.company']) ?? $device;
        });
    }

    /**
     * Deliver the device token once the customer has claimed the device in the panel.
     *
     * The caller proves physical access to the meter with the sticker claim code,
     * so knowing the device UUID alone is not enough to obtain the token.
     *
     * @return array{status: string, device_token?: string}
     */
    public function activate(string $deviceUuid, string $claimCode, Request $request): array
    {
        $device = Device::query()->where('device_uuid', $deviceUuid)->first();

        if ($device === null) {
            throw new HttpException(404, 'Device not found.');
        }

        $claimHash = Device::hashSecret(Device::normalizeClaimCode($claimCode));

        if (! hash_equals($device->claim_code_hash, $claimHash)) {
            throw new HttpException(403, 'Invalid claim code.');
        }

        if (! $device->isClaimed()) {
            return ['status' => 'pending'];
        }

        if ($device->token_delivered_at !== null) {
            throw new HttpException(409, 'Device already activated.');
        }

        $token = $device->plainDeviceToken();

        $device->forceFill([
            'token_delivered_at' => now(),
            'is_released' => false,
            'released_at' => null,
        ])->save();

        $this->audit->handle($device, 'token_delivered', null, $request);

        return [
            'status' => 'claimed',
            'device_token' => $token,
        ];
    }

    /**
     * Provision many devices (exact UUID list, or N generated UUIDs).
     *
     * @param  list<string>|null  $deviceUuids
     * @return list<array{device: Device, claim_code: string, device_token: string}>
     */
    public function provisionMany(
        ?int $count = null,
        ?array $deviceUuids = null,
        ?string $uuidPrefix = null,
        ?User $user = null,
        ?Request $request = null,
    ): array {
        if ($deviceUuids !== null) {
            $results = [];
            foreach ($deviceUuids as $uuid) {
                $results[] = $this->provisionWithUuid($uuid, $user, $request);
            }

            return $results;
        }

        $n = max(1, $count ?? 1);
        $results = [];
        for ($i = 0; $i < $n; $i++) {
            $results[] = $this->provisionOne($uuidPrefix, $user, $request);
        }

        return $results;
    }

    /**
     * @param  list<array{device: Device, claim_code: string, device_token: string}>  $results
     */
    public function stickerCsv(array $results): string
    {
        $lines = [['device_uuid', 'claim_code', 'qr_payload']];

        foreach ($results as $result) {
            $uuid = $result['device']->device_uuid;
            $claimCode = $result['claim_code'];
            $lines[] = [
                $uuid,
                $claimCode,
                Device::qrPayload($uuid, $claimCode),
            ];
        }

        $csv = '';
        foreach ($lines as $row) {
            $escaped = array_map(static function (string $field): string {
                return '"'.str_replace('"', '""', $field).'"';
            }, $row);
            $csv .= implode(',', $escaped).PHP_EOL;
        }

        return $csv;
    }

    public function regenerateClaimCode(Device $device, User $user, Request $request): string
    {
        $claimCode = Device::generateUniqueClaimCode();
        $newToken = Device::generateToken();

        $device->assignClaimCode($claimCode);
        $device->assignDeviceToken($newToken);
        $device->forceFill([
            'token_delivered_at' => null,
            'previous_device_token_hash' => null,
            'previous_device_token_encrypted' => null,
            'previous_token_expires_at' => null,
            'rotation_id' => null,
            'token_rotated_at' => null,
            'status' => DeviceStatus::Offline,
        ])->save();

        $this->audit->handle($device, 'regenerated_claim_code', $user, $request);

        return $claimCode;
    }

    /**
     * @return array{token: string, rotation_id: string}
     */
    public function regenerateToken(Device $device, User $user, Request $request): array
    {
        $oldToken = $device->plainDeviceToken();
        $newToken = Device::generateToken();
        $rotationId = (string) Str::uuid();

        $device->forceFill([
            'previous_device_token_hash' => Device::hashSecret($oldToken),
            'previous_device_token_encrypted' => $oldToken,
            'previous_token_expires_at' => now()->addHours(Device::TOKEN_GRACE_HOURS),
            'rotation_id' => $rotationId,
            'token_rotated_at' => now(),
        ]);
        $device->assignDeviceToken($newToken);
        $device->save();

        $this->audit->handle($device, 'regenerated_token', $user, $request, [
            'rotation_id' => $rotationId,
            'grace_hours' => Device::TOKEN_GRACE_HOURS,
        ]);

        return [
            'token' => $newToken,
            'rotation_id' => $rotationId,
        ];
    }

    public function release(Device $device, User $user, Request $request): void
    {
        DB::transaction(function () use ($device, $user, $request): void {
            // Drop channels (measurements / energy rows cascade) so a release fully clears panel state.
            $device->channels()->delete();

            $device->forceFill([
                'company_id' => null,
                'site_id' => null,
                'name' => null,
                'claimed_at' => null,
                'claimed_by_user_id' => null,
                'token_delivered_at' => null,
                'released_at' => now(),
                'is_released' => true,
                'status' => DeviceStatus::Offline,
                'previous_device_token_hash' => null,
                'previous_device_token_encrypted' => null,
                'previous_token_expires_at' => null,
                'rotation_id' => null,
                'token_rotated_at' => null,
            ]);
            // Keep current token hash so firmware still authenticates long enough to receive device_released.
            $device->save();

            $this->audit->handle($device, 'released', $user, $request);
        });
    }

    public function revealClaimCode(Device $device, User $user, Request $request): string
    {
        $this->audit->handle($device, 'revealed_claim_code', $user, $request);

        return $device->plainClaimCode();
    }

    public function revealDeviceToken(Device $device, User $user, Request $request): string
    {
        $this->audit->handle($device, 'revealed_device_token', $user, $request);

        return $device->plainDeviceToken();
    }

    /**
     * When the device authenticates with the new token during a rotation, drop the grace token.
     */
    public function finalizeRotationIfNeeded(Device $device, string $presentedToken): void
    {
        if (! $device->hasPendingRotation()) {
            return;
        }

        if ($device->tokenMatches($presentedToken)) {
            $rotationId = $device->rotation_id;
            $device->clearPreviousToken();
            $this->audit->handle($device, 'rotation_picked_up', null, request(), [
                'rotation_id' => $rotationId,
            ]);
        }
    }
}
