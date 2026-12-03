<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A commissioning command queued in the panel for the bridge to run on the meter's
 * serial link (pin table, calibration, zeroing).
 *
 * @property int $id
 * @property int $device_id
 * @property int|null $user_id
 * @property string $type
 * @property array<string, mixed>|null $payload
 * @property string $status
 * @property list<string>|null $output
 * @property string|null $error
 * @property Carbon $requested_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $completed_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Device $device
 * @property-read User|null $user
 */
class DeviceCommand extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    /**
     * Commands that only read state from the meter.
     *
     * @var list<string>
     */
    public const READ_ONLY_TYPES = ['pins', 'cal', 'ctinfo'];

    /**
     * Every command the bridge knows how to run.
     *
     * @var list<string>
     */
    public const TYPES = ['pins', 'cal', 'ctinfo', 'pin', 'swap', 'pinreset', 'zero', 'calv', 'calp'];

    /**
     * How long a queued command stays runnable.
     */
    public const TTL_SECONDS = 300;

    /**
     * A dispatched command that was never answered is offered to the bridge again
     * after this many seconds (the bridge may have crashed mid-command).
     */
    public const REDISPATCH_SECONDS = 60;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'user_id',
        'type',
        'payload',
        'status',
        'output',
        'error',
        'requested_at',
        'dispatched_at',
        'completed_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'output' => 'array',
            'requested_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_DISPATCHED], true);
    }

    public function isReadOnly(): bool
    {
        return in_array($this->type, self::READ_ONLY_TYPES, true);
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
