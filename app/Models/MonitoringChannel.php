<?php

namespace App\Models;

use App\Enums\ChannelType;
use Database\Factories\MonitoringChannelFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $device_id
 * @property string $name
 * @property int|null $ct_input
 * @property ChannelType $type
 * @property string $ct_ratio
 * @property string $calibration_factor
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Device $device
 * @property-read Collection<int, Measurement> $measurements
 */
class MonitoringChannel extends Model
{
    /** @use HasFactory<MonitoringChannelFactory> */
    use HasFactory;

    /**
     * Highest physical CT input a channel can be mapped to.
     *
     * Every input 1..MAX_CT_INPUTS gets its own stable chart color
     * (see BuildsEnergyDashboard::CHANNEL_COLORS).
     */
    public const MAX_CT_INPUTS = 9;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_id',
        'name',
        'ct_input',
        'type',
        'ct_ratio',
        'calibration_factor',
        'enabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ChannelType::class,
            'ct_input' => 'integer',
            'ct_ratio' => 'decimal:2',
            'calibration_factor' => 'decimal:4',
            'enabled' => 'boolean',
        ];
    }

    /**
     * Valid CT input numbers (1-based).
     *
     * @return list<int>
     */
    public static function ctInputs(): array
    {
        return range(1, self::MAX_CT_INPUTS);
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /**
     * @return HasMany<Measurement, $this>
     */
    public function measurements(): HasMany
    {
        return $this->hasMany(Measurement::class, 'channel_id');
    }

    /**
     * @return HasMany<EnergyHourly, $this>
     */
    public function hourlyEnergy(): HasMany
    {
        return $this->hasMany(EnergyHourly::class, 'channel_id');
    }

    /**
     * @return HasMany<EnergyDaily, $this>
     */
    public function dailyEnergy(): HasMany
    {
        return $this->hasMany(EnergyDaily::class, 'channel_id');
    }
}
