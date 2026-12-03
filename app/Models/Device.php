<?php

namespace App\Models;

use App\Enums\DeviceStatus;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int|null $company_id
 * @property int|null $site_id
 * @property string $device_uuid
 * @property string $claim_code_hash
 * @property string $claim_code_encrypted
 * @property string $device_token
 * @property string $device_token_hash
 * @property string|null $previous_device_token_hash
 * @property string|null $previous_device_token_encrypted
 * @property Carbon|null $previous_token_expires_at
 * @property string|null $rotation_id
 * @property Carbon|null $token_delivered_at
 * @property Carbon|null $token_rotated_at
 * @property Carbon|null $claimed_at
 * @property Carbon|null $released_at
 * @property int|null $claimed_by_user_id
 * @property bool $is_released
 * @property string|null $name
 * @property DeviceStatus $status
 * @property string|null $firmware_version
 * @property Carbon|null $last_seen_at
 * @property int|null $wifi_rssi
 * @property int $measurement_interval_seconds
 * @property array<string, mixed>|null $commissioning_snapshot
 * @property Carbon|null $commissioning_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Site|null $site
 * @property-read User|null $claimedBy
 * @property-read Collection<int, MonitoringChannel> $channels
 * @property-read Collection<int, Measurement> $measurements
 * @property-read Collection<int, DeviceCredentialAudit> $credentialAudits
 */
class Device extends Model
{
    /** @use HasFactory<DeviceFactory> */
    use HasFactory;

    public const DEFAULT_MEASUREMENT_INTERVAL_SECONDS = 60;

    public const OFFLINE_AFTER_INTERVALS = 3;

    /** @deprecated Use offlineAfterSeconds() / isEffectivelyOnline() instead. */
    public const OFFLINE_AFTER_MINUTES = 5;

    public const TOKEN_GRACE_HOURS = 24;

    public const CLAIM_CODE_LENGTH = 10;

    public const CLAIM_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'site_id',
        'device_uuid',
        'claim_code_hash',
        'claim_code_encrypted',
        'device_token',
        'device_token_hash',
        'previous_device_token_hash',
        'previous_device_token_encrypted',
        'previous_token_expires_at',
        'rotation_id',
        'token_delivered_at',
        'token_rotated_at',
        'claimed_at',
        'released_at',
        'claimed_by_user_id',
        'is_released',
        'name',
        'status',
        'firmware_version',
        'last_seen_at',
        'wifi_rssi',
        'measurement_interval_seconds',
        'commissioning_snapshot',
        'commissioning_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'device_token',
        'device_token_hash',
        'claim_code_hash',
        'claim_code_encrypted',
        'previous_device_token_hash',
        'previous_device_token_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeviceStatus::class,
            'claim_code_encrypted' => 'encrypted',
            'device_token' => 'encrypted',
            'previous_device_token_encrypted' => 'encrypted',
            'previous_token_expires_at' => 'datetime',
            'token_delivered_at' => 'datetime',
            'token_rotated_at' => 'datetime',
            'claimed_at' => 'datetime',
            'released_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'wifi_rssi' => 'integer',
            'measurement_interval_seconds' => 'integer',
            'commissioning_snapshot' => 'array',
            'commissioning_at' => 'datetime',
            'is_released' => 'boolean',
        ];
    }

    public function measurementIntervalSeconds(): int
    {
        $interval = (int) ($this->measurement_interval_seconds ?: self::DEFAULT_MEASUREMENT_INTERVAL_SECONDS);

        return max(1, $interval);
    }

    public function offlineAfterSeconds(): int
    {
        return $this->measurementIntervalSeconds() * self::OFFLINE_AFTER_INTERVALS;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function claimedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by_user_id');
    }

    /**
     * @return HasMany<MonitoringChannel, $this>
     */
    public function channels(): HasMany
    {
        return $this->hasMany(MonitoringChannel::class);
    }

    /**
     * @return HasMany<Measurement, $this>
     */
    public function measurements(): HasMany
    {
        return $this->hasMany(Measurement::class);
    }

    /**
     * @return HasMany<DeviceCredentialAudit, $this>
     */
    public function credentialAudits(): HasMany
    {
        return $this->hasMany(DeviceCredentialAudit::class);
    }

    /**
     * @return HasMany<DeviceCommand, $this>
     */
    public function commands(): HasMany
    {
        return $this->hasMany(DeviceCommand::class);
    }

    /**
     * @return HasMany<DeviceIngestBatch, $this>
     */
    public function ingestBatches(): HasMany
    {
        return $this->hasMany(DeviceIngestBatch::class);
    }

    public function markSeen(?int $wifiRssi = null, ?string $firmwareVersion = null): void
    {
        $attributes = [
            'status' => DeviceStatus::Online,
            'last_seen_at' => now(),
        ];

        if ($wifiRssi !== null) {
            $attributes['wifi_rssi'] = $wifiRssi;
        }

        if ($firmwareVersion !== null) {
            $attributes['firmware_version'] = $firmwareVersion;
        }

        $this->forceFill($attributes)->save();
    }

    public function isEffectivelyOnline(): bool
    {
        if ($this->last_seen_at === null || $this->is_released || ! $this->isClaimed()) {
            return false;
        }

        return $this->last_seen_at->gt(now()->subSeconds($this->offlineAfterSeconds()));
    }

    public function isClaimed(): bool
    {
        return $this->company_id !== null && $this->site_id !== null && $this->claimed_at !== null && ! $this->is_released;
    }

    /**
     * Devices visible in the panel (claimed, not released), optionally scoped to a company user.
     *
     * @param  Builder<Device>  $query
     * @return Builder<Device>
     */
    public function scopeClaimedInPanel(Builder $query, ?User $user = null): Builder
    {
        $query
            ->whereNotNull('company_id')
            ->whereNotNull('site_id')
            ->whereNotNull('claimed_at')
            ->where('is_released', false);

        if ($user !== null && $user->company_id !== null) {
            $query->where('company_id', $user->company_id);
        }

        return $query;
    }

    public function isAwaitingActivation(): bool
    {
        return $this->isClaimed() && $this->token_delivered_at === null;
    }

    public function hasPendingRotation(): bool
    {
        return $this->previous_device_token_hash !== null
            && $this->previous_token_expires_at !== null
            && $this->previous_token_expires_at->isFuture()
            && $this->rotation_id !== null;
    }

    /**
     * @return 'ok'|'rotation_pending'|'released'|'pending_activation'
     */
    public function credentialsStatus(): string
    {
        if ($this->is_released || ($this->released_at !== null && $this->company_id === null)) {
            return 'released';
        }

        if ($this->isAwaitingActivation()) {
            return 'pending_activation';
        }

        if ($this->hasPendingRotation()) {
            return 'rotation_pending';
        }

        return 'ok';
    }

    /**
     * Panel-facing lifecycle status.
     *
     * @return 'pending'|'active'|'offline'|'unclaimed'|'released'
     */
    public function pairingStatus(): string
    {
        if ($this->is_released || ($this->released_at !== null && $this->company_id === null)) {
            return 'released';
        }

        if (! $this->isClaimed()) {
            return 'unclaimed';
        }

        if ($this->token_delivered_at === null) {
            return 'pending';
        }

        return $this->isEffectivelyOnline() ? 'active' : 'offline';
    }

    public function plainClaimCode(): string
    {
        return (string) $this->claim_code_encrypted;
    }

    public function plainDeviceToken(): string
    {
        return (string) $this->device_token;
    }

    public function plainPreviousDeviceToken(): ?string
    {
        if ($this->previous_device_token_encrypted === null) {
            return null;
        }

        return (string) $this->previous_device_token_encrypted;
    }

    public function assignDeviceToken(string $plainToken): void
    {
        $this->device_token = $plainToken;
        $this->device_token_hash = self::hashSecret($plainToken);
    }

    public function assignClaimCode(string $claimCode): void
    {
        $normalized = self::normalizeClaimCode($claimCode);
        $this->claim_code_encrypted = $normalized;
        $this->claim_code_hash = self::hashSecret($normalized);
    }

    public function clearPreviousToken(): void
    {
        $this->forceFill([
            'previous_device_token_hash' => null,
            'previous_device_token_encrypted' => null,
            'previous_token_expires_at' => null,
            'rotation_id' => null,
        ])->save();
    }

    public static function hashSecret(string $value): string
    {
        return hash('sha256', $value);
    }

    public static function normalizeClaimCode(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', $code) ?? '');
    }

    public static function generateToken(): string
    {
        return Str::password(40, symbols: false);
    }

    public static function generateUuid(): string
    {
        return (string) Str::uuid();
    }

    public static function generateClaimCode(): string
    {
        $code = '';
        $max = strlen(self::CLAIM_ALPHABET) - 1;

        for ($i = 0; $i < self::CLAIM_CODE_LENGTH; $i++) {
            $code .= self::CLAIM_ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    public static function generateUniqueClaimCode(): string
    {
        do {
            $code = self::generateClaimCode();
            $exists = self::query()->where('claim_code_hash', self::hashSecret($code))->exists();
        } while ($exists);

        return $code;
    }

    public static function findByDeviceToken(string $plainToken): ?self
    {
        $hash = self::hashSecret($plainToken);

        $current = self::query()->where('device_token_hash', $hash)->first();

        if ($current !== null) {
            return $current;
        }

        return self::query()
            ->where('previous_device_token_hash', $hash)
            ->where('previous_token_expires_at', '>', now())
            ->first();
    }

    public function tokenMatches(string $plainToken): bool
    {
        return hash_equals($this->device_token_hash, self::hashSecret($plainToken));
    }

    public function previousTokenMatches(string $plainToken): bool
    {
        if ($this->previous_device_token_hash === null || $this->previous_token_expires_at === null) {
            return false;
        }

        if ($this->previous_token_expires_at->isPast()) {
            return false;
        }

        return hash_equals($this->previous_device_token_hash, self::hashSecret($plainToken));
    }

    public static function qrPayload(string $deviceUuid, string $claimCode): string
    {
        return json_encode([
            'v' => 1,
            'device_uuid' => $deviceUuid,
            'claim_code' => $claimCode,
        ], JSON_THROW_ON_ERROR);
    }
}
