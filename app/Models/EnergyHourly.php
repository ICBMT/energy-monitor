<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $device_id
 * @property int $channel_id
 * @property Carbon $date
 * @property int $hour
 * @property string|null $avg_power
 * @property string|null $max_power
 * @property int $sample_count
 * @property string $energy_kwh
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EnergyHourly extends Model
{
    protected $table = 'energy_hourly';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'channel_id',
        'date',
        'hour',
        'avg_power',
        'max_power',
        'sample_count',
        'energy_kwh',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'hour' => 'integer',
            'avg_power' => 'decimal:3',
            'max_power' => 'decimal:3',
            'sample_count' => 'integer',
            'energy_kwh' => 'decimal:6',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /**
     * @return BelongsTo<MonitoringChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(MonitoringChannel::class, 'channel_id');
    }
}
