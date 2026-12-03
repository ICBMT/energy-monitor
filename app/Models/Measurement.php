<?php

namespace App\Models;

use Database\Factories\MeasurementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $device_id
 * @property int $channel_id
 * @property string|null $voltage
 * @property string|null $current
 * @property string|null $power
 * @property string|null $power_factor
 * @property string|null $energy_wh
 * @property string|null $min_voltage
 * @property string|null $max_voltage
 * @property string|null $min_current
 * @property string|null $max_current
 * @property Carbon $recorded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Device $device
 * @property-read MonitoringChannel $channel
 */
class Measurement extends Model
{
    /** @use HasFactory<MeasurementFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'channel_id',
        'voltage',
        'current',
        'power',
        'power_factor',
        'energy_wh',
        'min_voltage',
        'max_voltage',
        'min_current',
        'max_current',
        'recorded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'voltage' => 'decimal:3',
            'current' => 'decimal:4',
            'power' => 'decimal:3',
            'power_factor' => 'decimal:4',
            'energy_wh' => 'decimal:3',
            'min_voltage' => 'decimal:3',
            'max_voltage' => 'decimal:3',
            'min_current' => 'decimal:4',
            'max_current' => 'decimal:4',
            'recorded_at' => 'datetime',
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
