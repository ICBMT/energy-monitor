<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Idempotency record for a batched measurement upload.
 *
 * @property int $id
 * @property int $device_id
 * @property string $batch_id
 * @property int $measurement_count
 * @property Carbon $recorded_at
 * @property list<int> $measurement_ids
 * @property Carbon $created_at
 * @property-read Device $device
 */
class DeviceIngestBatch extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'batch_id',
        'measurement_count',
        'recorded_at',
        'measurement_ids',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'measurement_count' => 'integer',
            'recorded_at' => 'datetime',
            'measurement_ids' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
