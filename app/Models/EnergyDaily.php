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
 * @property string $energy_kwh
 * @property string|null $peak_power
 * @property string|null $avg_power
 * @property int $sample_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EnergyDaily extends Model
{
    protected $table = 'energy_daily';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'channel_id',
        'date',
        'energy_kwh',
        'peak_power',
        'sample_count',
        'avg_power',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'energy_kwh' => 'decimal:6',
            'peak_power' => 'decimal:3',
            'sample_count' => 'integer',
            'avg_power' => 'decimal:3',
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
