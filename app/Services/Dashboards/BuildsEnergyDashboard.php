<?php

namespace App\Services\Dashboards;

use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class BuildsEnergyDashboard
{
    /**
     * Stable palette: one color per physical CT input (index 0 = CT 1), so a
     * channel keeps the same color on every chart, card, and table of the app.
     *
     * @var list<string>
     */
    public const CHANNEL_COLORS = [
        '#0ea5e9', // CT 1 - sky
        '#10b981', // CT 2 - emerald
        '#f59e0b', // CT 3 - amber
        '#8b5cf6', // CT 4 - violet
        '#ef4444', // CT 5 - red
        '#14b8a6', // CT 6 - teal
        '#ec4899', // CT 7 - pink
        '#6366f1', // CT 8 - indigo
        '#f97316', // CT 9 - orange
    ];

    public const TOTAL_COLOR = '#64748b';

    /**
     * Color assigned to a physical CT input (1-based).
     */
    public static function ctColor(int $ctInput): string
    {
        $index = max(1, $ctInput) - 1;

        return self::CHANNEL_COLORS[$index % count(self::CHANNEL_COLORS)];
    }

    /**
     * Resolve a claimed (non-released) device by UUID, falling back to the oldest visible device.
     */
    public function resolveDevice(?string $deviceUuid = null, ?User $user = null): ?Device
    {
        $query = Device::query()
            ->claimedInPanel($user)
            ->with(['site.company', 'channels']);

        if ($deviceUuid !== null && $deviceUuid !== '') {
            $matched = (clone $query)->where('device_uuid', $deviceUuid)->first();

            if ($matched !== null) {
                return $matched;
            }
        }

        return $query->orderBy('id')->first();
    }

    /**
     * @return list<array{id: int, name: string, device_uuid: string, status: string, status_label: string}>
     */
    public function deviceOptions(?User $user = null): array
    {
        return Device::query()
            ->claimedInPanel($user)
            ->orderBy('id')
            // isEffectivelyOnline() needs the claim/interval columns, otherwise every
            // option would be reported as offline.
            ->get([
                'id',
                'company_id',
                'site_id',
                'claimed_at',
                'is_released',
                'measurement_interval_seconds',
                'name',
                'device_uuid',
                'status',
                'last_seen_at',
            ])
            ->map(function (Device $device) {
                $online = $device->isEffectivelyOnline();

                return [
                    'id' => $device->id,
                    'name' => $device->name ?? $device->device_uuid,
                    'device_uuid' => $device->device_uuid,
                    'status' => $online ? 'online' : 'offline',
                    'status_label' => $online ? 'Online' : 'Offline',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function home(?Device $device = null, ?User $user = null): array
    {
        $devices = $this->deviceOptions($user);
        $device ??= $this->resolveDevice(user: $user);

        if ($device === null) {
            return [
                'device' => null,
                'devices' => $devices,
                'channel_cards' => [],
                'totals' => null,
                'power_chart' => [
                    'series' => [],
                    'points' => [],
                    'include_total' => false,
                ],
            ];
        }

        $channels = $this->enabledChannels($device);
        $colors = $this->channelColorMap($device);
        $today = now()->toDateString();
        $windowStart = now()->subHours(6);
        $windowEnd = now();

        $dailyByChannel = EnergyDaily::query()
            ->where('device_id', $device->id)
            ->whereIn('channel_id', $channels->pluck('id'))
            ->whereDate('date', $today)
            ->get()
            ->keyBy('channel_id');

        $latestByChannel = $this->latestMeasurementsByChannel($device, $channels);

        $channelCards = [];
        $totalPower = 0.0;
        $hasPower = false;
        $totalEnergy = 0.0;
        $voltage = null;
        $channelPeakFallback = null;
        $offlineAfterSeconds = $device->offlineAfterSeconds();

        foreach ($channels as $index => $channel) {
            $latest = $latestByChannel->get($channel->id);
            $daily = $dailyByChannel->get($channel->id);
            $power = $latest?->power !== null ? (float) $latest->power : null;
            $energy = $daily?->energy_kwh !== null ? (float) $daily->energy_kwh : 0.0;
            $peak = $daily?->peak_power !== null ? (float) $daily->peak_power : null;
            $recordedAt = $latest?->recorded_at;
            $channelOnline = $recordedAt !== null
                && $recordedAt->gt(now()->subSeconds($offlineAfterSeconds));

            if ($power !== null) {
                $totalPower += $power;
                $hasPower = true;
            }

            $totalEnergy += $energy;

            if ($peak !== null) {
                $channelPeakFallback = $channelPeakFallback === null
                    ? $peak
                    : max($channelPeakFallback, $peak);
            }

            if ($voltage === null && $latest?->voltage !== null) {
                $voltage = (float) $latest->voltage;
            }

            $channelCards[] = [
                'id' => $channel->id,
                'name' => $channel->name,
                'ct_input' => $channel->ct_input,
                'color' => $colors[$channel->id] ?? $this->channelColor($index),
                'power_w' => $power,
                'current_a' => $latest?->current !== null ? (float) $latest->current : null,
                'today_energy_kwh' => $energy,
                'percent_of_total' => null,
                'status' => $channelOnline ? 'online' : 'offline',
                'status_label' => $channelOnline ? 'Online' : 'Offline',
                'recorded_at' => $recordedAt?->toIso8601String(),
            ];
        }

        foreach ($channelCards as &$card) {
            $card['percent_of_total'] = $totalEnergy > 0
                ? round(($card['today_energy_kwh'] / $totalEnergy) * 100, 1)
                : ($hasPower && $card['power_w'] !== null && $totalPower > 0
                    ? round(($card['power_w'] / $totalPower) * 100, 1)
                    : null);
        }
        unset($card);

        $includeTotal = $channels->count() > 1;
        $peakPower = $this->peakTotalPowerToday($device, $channels) ?? $channelPeakFallback;

        return [
            'device' => $this->presentDevice($device),
            'devices' => $devices,
            'channel_cards' => $channelCards,
            'totals' => [
                'power_w' => $hasPower ? $totalPower : null,
                'today_energy_kwh' => $totalEnergy,
                'peak_power_today_w' => $peakPower,
                'voltage_v' => $voltage,
                'include_total' => $includeTotal,
            ],
            'power_chart' => $this->multiChannelMetricChart(
                $device,
                $channels,
                $windowStart,
                $windowEnd,
                'power',
                includeTotal: $includeTotal,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function live(?Device $device = null, ?User $user = null): array
    {
        return $this->home($device, $user);
    }

    /**
     * @return array<string, mixed>
     */
    public function history(
        string $range = 'today',
        ?string $from = null,
        ?string $to = null,
        ?Device $device = null,
        ?int $channelId = null,
    ): array {
        $device ??= $this->resolveDevice();
        [$start, $end, $resolvedRange] = $this->resolveRange($range, $from, $to);

        if ($device === null) {
            return [
                'device' => null,
                'channels' => [],
                'channel_id' => null,
                'range' => $resolvedRange,
                'from' => $start->toIso8601String(),
                'to' => $end->toIso8601String(),
                'series' => [
                    'power' => ['series' => [], 'points' => [], 'include_total' => false],
                    'voltage' => ['series' => [], 'points' => [], 'include_total' => false],
                    'current' => ['series' => [], 'points' => [], 'include_total' => false],
                    'energy' => ['mode' => 'hourly', 'series' => [], 'points' => [], 'include_total' => false],
                ],
            ];
        }

        $allEnabled = $this->enabledChannels($device);
        $colors = $this->channelColorMap($device);
        $selectedChannels = $this->resolveHistoryChannels($allEnabled, $channelId);
        $includeTotal = $selectedChannels->count() > 1;
        $resolvedChannelId = $channelId !== null && $allEnabled->contains('id', $channelId)
            ? $channelId
            : null;

        return [
            'device' => $this->presentDevice($device),
            'channels' => $allEnabled->values()->map(fn (MonitoringChannel $channel) => [
                'id' => $channel->id,
                'name' => $channel->name,
                'ct_input' => $channel->ct_input,
                'color' => $colors[$channel->id] ?? $this->channelColor(0),
            ])->all(),
            'channel_id' => $resolvedChannelId,
            'range' => $resolvedRange,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'series' => [
                'power' => $this->multiChannelMetricChart(
                    $device,
                    $selectedChannels,
                    $start,
                    $end,
                    'power',
                    includeTotal: $includeTotal,
                ),
                'voltage' => $this->multiChannelMetricChart(
                    $device,
                    $selectedChannels,
                    $start,
                    $end,
                    'voltage',
                    includeTotal: false,
                ),
                'current' => $this->multiChannelMetricChart(
                    $device,
                    $selectedChannels,
                    $start,
                    $end,
                    'current',
                    includeTotal: $includeTotal,
                ),
                'energy' => $this->energyBarSeries(
                    $device,
                    $selectedChannels,
                    $start,
                    $end,
                    includeTotal: $includeTotal,
                ),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function channels(?Device $device = null): array
    {
        $device ??= $this->resolveDevice();

        if ($device === null) {
            return [];
        }

        $colors = $this->channelColorMap($device);

        return $device->channels()
            ->orderBy('id')
            ->get()
            ->map(function (MonitoringChannel $channel) use ($device, $colors) {
                $latest = $this->latestMeasurement($device, $channel);

                return [
                    'id' => $channel->id,
                    'name' => $channel->name,
                    'ct_input' => $channel->ct_input,
                    'color' => $colors[$channel->id] ?? $this->channelColor(0),
                    'type' => $channel->type->value,
                    'type_label' => $channel->type->label(),
                    'ct_ratio' => (float) $channel->ct_ratio,
                    'calibration_factor' => (float) $channel->calibration_factor,
                    'enabled' => $channel->enabled,
                    'live' => [
                        'power_w' => $latest?->power !== null ? (float) $latest->power : null,
                        'voltage_v' => $latest?->voltage !== null ? (float) $latest->voltage : null,
                        'current_a' => $latest?->current !== null ? (float) $latest->current : null,
                        'power_factor' => $latest?->power_factor !== null ? (float) $latest->power_factor : null,
                        'recorded_at' => $latest?->recorded_at?->toIso8601String(),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    public function resolveRange(string $range, ?string $from, ?string $to): array
    {
        $now = now();

        return match ($range) {
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay(), 'yesterday'],
            '7d' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay(), '7d'],
            '30d' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay(), '30d'],
            'custom' => [
                $from ? Carbon::parse($from)->startOfDay() : $now->copy()->startOfDay(),
                $to ? Carbon::parse($to)->endOfDay() : $now->copy()->endOfDay(),
                'custom',
            ],
            default => [$now->copy()->startOfDay(), $now->copy()->endOfDay(), 'today'],
        };
    }

    /**
     * @return Collection<int, MonitoringChannel>
     */
    private function enabledChannels(Device $device): Collection
    {
        $device->loadMissing('channels');

        return $device->channels
            ->where('enabled', true)
            ->sortBy('id')
            ->values();
    }

    /**
     * @param  Collection<int, MonitoringChannel>  $enabled
     * @return Collection<int, MonitoringChannel>
     */
    private function resolveHistoryChannels(Collection $enabled, ?int $channelId): Collection
    {
        if ($channelId === null) {
            return $enabled;
        }

        $matched = $enabled->firstWhere('id', $channelId);

        return $matched !== null ? collect([$matched]) : $enabled;
    }

    private function channelColor(int $index): string
    {
        return self::CHANNEL_COLORS[$index % count(self::CHANNEL_COLORS)];
    }

    /**
     * Map every channel of the device to a stable color.
     *
     * Channels mapped to a CT input always use that input's color. Channels
     * without a CT input get the first palette slot that no CT input on the
     * device is using, so colors never collide while free slots remain.
     *
     * @return array<int, string>
     */
    private function channelColorMap(Device $device): array
    {
        $device->loadMissing('channels');
        $channels = $device->channels->sortBy('id')->values();

        $colors = [];
        $used = [];

        foreach ($channels as $channel) {
            if ($channel->ct_input === null) {
                continue;
            }

            $color = self::ctColor((int) $channel->ct_input);
            $colors[$channel->id] = $color;
            $used[$color] = true;
        }

        $free = array_values(array_diff(self::CHANNEL_COLORS, array_keys($used)));
        $freeIndex = 0;
        $overflow = 0;

        foreach ($channels as $channel) {
            if (isset($colors[$channel->id])) {
                continue;
            }

            $colors[$channel->id] = $freeIndex < count($free)
                ? $free[$freeIndex++]
                : self::CHANNEL_COLORS[$overflow++ % count(self::CHANNEL_COLORS)];
        }

        return $colors;
    }

    private function channelKey(int $channelId): string
    {
        return 'c_'.$channelId;
    }

    /**
     * @param  Collection<int, MonitoringChannel>  $channels
     * @return Collection<int, Measurement>
     */
    private function latestMeasurementsByChannel(Device $device, Collection $channels): Collection
    {
        if ($channels->isEmpty()) {
            return collect();
        }

        $channelIds = $channels->pluck('id')->all();

        // Aggregate first so we do not load the full measurement history.
        $latestTimes = Measurement::query()
            ->selectRaw('channel_id, MAX(recorded_at) as recorded_at')
            ->where('device_id', $device->id)
            ->whereIn('channel_id', $channelIds)
            ->groupBy('channel_id')
            ->get();

        if ($latestTimes->isEmpty()) {
            return collect();
        }

        $query = Measurement::query()->where('device_id', $device->id)->where(function ($builder) use ($latestTimes) {
            foreach ($latestTimes as $row) {
                $builder->orWhere(function ($inner) use ($row) {
                    $inner->where('channel_id', $row->channel_id)
                        ->where('recorded_at', $row->recorded_at);
                });
            }
        });

        return $query->get()->keyBy('channel_id');
    }

    private function latestMeasurement(Device $device, ?MonitoringChannel $channel): ?Measurement
    {
        if ($channel === null) {
            return null;
        }

        return Measurement::query()
            ->where('device_id', $device->id)
            ->where('channel_id', $channel->id)
            ->orderByDesc('recorded_at')
            ->first();
    }

    /**
     * @param  Collection<int, MonitoringChannel>  $channels
     * @return array{series: list<array<string, mixed>>, points: list<array<string, mixed>>, include_total: bool}
     */
    private function multiChannelMetricChart(
        Device $device,
        Collection $channels,
        Carbon $start,
        Carbon $end,
        string $column,
        bool $includeTotal,
    ): array {
        $colors = $this->channelColorMap($device);

        if ($channels->isEmpty()) {
            return [
                'series' => [],
                'points' => [],
                'include_total' => false,
            ];
        }

        $seriesMeta = $channels->values()->map(function (MonitoringChannel $channel) use ($colors) {
            return [
                'id' => $channel->id,
                'name' => $channel->name,
                'key' => $this->channelKey($channel->id),
                'color' => $colors[$channel->id] ?? $this->channelColor(0),
            ];
        })->all();

        if ($includeTotal) {
            $seriesMeta[] = [
                'id' => null,
                'name' => 'Total',
                'key' => 'total',
                'color' => self::TOTAL_COLOR,
            ];
        }

        /** @var Collection<int, Measurement> $rows */
        $rows = Measurement::query()
            ->where('device_id', $device->id)
            ->whereIn('channel_id', $channels->pluck('id'))
            ->whereBetween('recorded_at', [$start, $end])
            ->orderBy('recorded_at')
            ->get(['channel_id', 'recorded_at', $column]);

        /** @var array<string, array<string, float|null>> $byTime */
        $byTime = [];

        foreach ($rows as $row) {
            $t = $row->recorded_at->toIso8601String();
            $key = $this->channelKey((int) $row->channel_id);
            $byTime[$t] ??= [];
            $byTime[$t][$key] = $row->{$column} !== null ? (float) $row->{$column} : null;
        }

        ksort($byTime);

        $points = [];

        foreach ($byTime as $t => $values) {
            $point = ['t' => $t];

            foreach ($seriesMeta as $meta) {
                if ($meta['key'] === 'total') {
                    continue;
                }

                $point[$meta['key']] = $values[$meta['key']] ?? null;
            }

            if ($includeTotal) {
                $sum = 0.0;
                $hasValue = false;

                foreach ($channels as $channel) {
                    $value = $point[$this->channelKey($channel->id)] ?? null;

                    if ($value !== null) {
                        $sum += $value;
                        $hasValue = true;
                    }
                }

                $point['total'] = $hasValue ? $sum : null;
            }

            $points[] = $point;
        }

        return [
            'series' => $seriesMeta,
            'points' => $points,
            'include_total' => $includeTotal,
        ];
    }

    /**
     * Energy bars from energy_hourly (≤48h) or energy_daily (>48h).
     *
     * @param  Collection<int, MonitoringChannel>  $channels
     * @return array{mode: string, series: list<array<string, mixed>>, points: list<array<string, mixed>>, include_total: bool}
     */
    private function energyBarSeries(
        Device $device,
        Collection $channels,
        Carbon $start,
        Carbon $end,
        bool $includeTotal,
    ): array {
        $colors = $this->channelColorMap($device);

        if ($channels->isEmpty()) {
            return [
                'mode' => 'hourly',
                'series' => [],
                'points' => [],
                'include_total' => false,
            ];
        }

        $seriesMeta = $channels->values()->map(function (MonitoringChannel $channel) use ($colors) {
            return [
                'id' => $channel->id,
                'name' => $channel->name,
                'key' => $this->channelKey($channel->id),
                'color' => $colors[$channel->id] ?? $this->channelColor(0),
            ];
        })->all();

        if ($includeTotal) {
            $seriesMeta[] = [
                'id' => null,
                'name' => 'Total',
                'key' => 'total',
                'color' => self::TOTAL_COLOR,
            ];
        }

        $useHourly = abs($end->diffInHours($start)) <= 48;
        $channelIds = $channels->pluck('id')->all();

        if ($useHourly) {
            $rows = EnergyHourly::query()
                ->where('device_id', $device->id)
                ->whereIn('channel_id', $channelIds)
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->orderBy('date')
                ->orderBy('hour')
                ->get(['channel_id', 'date', 'hour', 'energy_kwh']);

            /** @var array<string, array<string, float>> $byBucket */
            $byBucket = [];

            foreach ($rows as $row) {
                $t = $row->date->copy()->setTime((int) $row->hour, 0)->toIso8601String();
                $key = $this->channelKey((int) $row->channel_id);
                $byBucket[$t] ??= [];
                $byBucket[$t][$key] = (float) $row->energy_kwh;
            }
        } else {
            $rows = EnergyDaily::query()
                ->where('device_id', $device->id)
                ->whereIn('channel_id', $channelIds)
                ->whereDate('date', '>=', $start->toDateString())
                ->whereDate('date', '<=', $end->toDateString())
                ->orderBy('date')
                ->get(['channel_id', 'date', 'energy_kwh']);

            /** @var array<string, array<string, float>> $byBucket */
            $byBucket = [];

            foreach ($rows as $row) {
                $t = $row->date->toDateString();
                $key = $this->channelKey((int) $row->channel_id);
                $byBucket[$t] ??= [];
                $byBucket[$t][$key] = (float) $row->energy_kwh;
            }
        }

        ksort($byBucket);

        $points = [];

        foreach ($byBucket as $t => $values) {
            $point = ['t' => $t];
            $sum = 0.0;

            foreach ($channels as $channel) {
                $key = $this->channelKey($channel->id);
                $value = $values[$key] ?? 0.0;
                $point[$key] = $value;
                $sum += $value;
            }

            if ($includeTotal) {
                $point['total'] = $sum;
            }

            $points[] = $point;
        }

        return [
            'mode' => $useHourly ? 'hourly' : 'daily',
            'series' => $seriesMeta,
            'points' => $points,
            'include_total' => $includeTotal,
        ];
    }

    /**
     * Highest simultaneous (minute-bucketed) total draw across enabled channels today.
     *
     * @param  Collection<int, MonitoringChannel>  $channels
     */
    private function peakTotalPowerToday(Device $device, Collection $channels): ?float
    {
        if ($channels->isEmpty()) {
            return null;
        }

        $rows = Measurement::query()
            ->where('device_id', $device->id)
            ->whereIn('channel_id', $channels->pluck('id'))
            ->where('recorded_at', '>=', now()->startOfDay())
            ->whereNotNull('power')
            ->orderBy('recorded_at')
            ->get(['channel_id', 'power', 'recorded_at']);

        if ($rows->isEmpty()) {
            return null;
        }

        /** @var array<string, array<int, float>> $buckets */
        $buckets = [];

        foreach ($rows as $row) {
            $bucket = $row->recorded_at?->format('Y-m-d H:i');

            if ($bucket === null) {
                continue;
            }

            $buckets[$bucket][(int) $row->channel_id] = (float) $row->power;
        }

        $peak = null;

        foreach ($buckets as $powers) {
            $sum = array_sum($powers);
            $peak = $peak === null ? $sum : max($peak, $sum);
        }

        return $peak;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDevice(Device $device): array
    {
        $online = $device->isEffectivelyOnline();

        return [
            'id' => $device->id,
            'name' => $device->name,
            'device_uuid' => $device->device_uuid,
            'status' => $online ? 'online' : 'offline',
            'status_label' => $online ? 'Online' : 'Offline',
            'firmware_version' => $device->firmware_version,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'wifi_rssi' => $device->wifi_rssi,
            'measurement_interval_seconds' => $device->measurementIntervalSeconds(),
            'offline_after_seconds' => $device->offlineAfterSeconds(),
            'site' => $device->site ? [
                'id' => $device->site->id,
                'name' => $device->site->name,
                'timezone' => $device->site->timezone,
                'company' => $device->site->company ? [
                    'id' => $device->site->company->id,
                    'name' => $device->site->company->name,
                ] : null,
            ] : null,
        ];
    }
}
