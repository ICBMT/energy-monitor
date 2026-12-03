<?php

namespace Database\Seeders;

use App\Enums\ChannelType;
use App\Enums\DeviceStatus;
use App\Models\Company;
use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoEnergySeeder extends Seeder
{
    public const DEMO_DEVICE_UUID = 'esp32-demo-0001';

    public const DEMO_DEVICE_TOKEN = 'demo-device-token-change-me-in-production';

    public const DEMO_CLAIM_CODE = 'DEMOK7F29Q';

    /**
     * One demo channel per physical CT input (CT 1 .. CT 9), each with a
     * distinct load profile so every chart shows nine different curves.
     *
     * @var list<array{name: string, type: ChannelType, base_w: float, profile: string}>
     */
    private const CHANNELS = [
        ['name' => 'Bulb', 'type' => ChannelType::Load, 'base_w' => 180.0, 'profile' => 'lighting'],
        ['name' => 'AC', 'type' => ChannelType::AcPower, 'base_w' => 1850.0, 'profile' => 'cooling'],
        ['name' => 'Fridge', 'type' => ChannelType::Load, 'base_w' => 150.0, 'profile' => 'cycling'],
        ['name' => 'Water heater', 'type' => ChannelType::Load, 'base_w' => 2100.0, 'profile' => 'morning_evening'],
        ['name' => 'EV charger', 'type' => ChannelType::Load, 'base_w' => 6600.0, 'profile' => 'overnight'],
        ['name' => 'Office sockets', 'type' => ChannelType::Load, 'base_w' => 430.0, 'profile' => 'workday'],
        ['name' => 'Server rack', 'type' => ChannelType::Load, 'base_w' => 640.0, 'profile' => 'constant'],
        ['name' => 'Solar', 'type' => ChannelType::Solar, 'base_w' => 3400.0, 'profile' => 'solar'],
        ['name' => 'Grid', 'type' => ChannelType::Grid, 'base_w' => 950.0, 'profile' => 'grid'],
    ];

    private const SAMPLE_MINUTES = 5;

    private const DAYS = 7;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException(
                'The demo seeder is disabled in production: it creates a meter with a public token and seven days of sample readings.',
            );
        }

        // Make sure the admin, company and site exist first.
        $this->call(BootstrapSeeder::class);

        $company = Company::query()->firstOrCreate([
            'name' => (string) env('COMPANY_NAME', 'Acme Energy'),
        ]);

        $admin = User::query()->where('email', env('ADMIN_EMAIL', 'admin@energy.local'))->firstOrFail();

        $site = Site::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'name' => (string) env('SITE_NAME', 'Main Facility'),
            ],
            [
                'address' => '100 Industrial Way',
                'timezone' => 'UTC',
            ],
        );

        $device = Device::query()->firstOrNew(['device_uuid' => self::DEMO_DEVICE_UUID]);
        $device->fill([
            'company_id' => $company->id,
            'site_id' => $site->id,
            'name' => 'ESP32 Main Meter',
            'status' => DeviceStatus::Online,
            'firmware_version' => '1.0.0',
            'last_seen_at' => now(),
            'wifi_rssi' => -52,
            'measurement_interval_seconds' => 60,
            'claimed_at' => now(),
            'claimed_by_user_id' => $admin->id,
            'token_delivered_at' => now(),
            'is_released' => false,
            'released_at' => null,
        ]);
        $device->assignClaimCode(self::DEMO_CLAIM_CODE);
        $device->assignDeviceToken(self::DEMO_DEVICE_TOKEN);
        $device->save();

        // The demo device always gets exactly the nine CT channels below.
        MonitoringChannel::query()->where('device_id', $device->id)->delete();

        $channels = [];

        foreach (self::CHANNELS as $index => $definition) {
            $channels[] = MonitoringChannel::query()->create([
                'device_id' => $device->id,
                'name' => $definition['name'],
                'ct_input' => $index + 1,
                'type' => $definition['type'],
                'ct_ratio' => 100,
                'calibration_factor' => 1.0,
                'enabled' => true,
            ]);
        }

        $this->seedMeasurements($device, $channels);

        $this->command?->info('Device UUID: '.$device->device_uuid);
        $this->command?->info('Claim code: '.self::DEMO_CLAIM_CODE);
        $this->command?->info('Device Token: '.self::DEMO_DEVICE_TOKEN);
        $this->command?->info('Channels: '.count($channels).' (CT 1 .. CT '.count($channels).')');
        $this->command?->warn('Demo data only: sample readings and a public device token. Do not seed this on a production install.');
    }

    /**
     * @param  list<MonitoringChannel>  $channels
     */
    private function seedMeasurements(Device $device, array $channels): void
    {
        Measurement::query()->where('device_id', $device->id)->delete();
        EnergyHourly::query()->where('device_id', $device->id)->delete();
        EnergyDaily::query()->where('device_id', $device->id)->delete();

        $now = now()->startOfMinute();
        $rows = [];
        $hourlyBuckets = [];
        $dailyBuckets = [];

        for ($minutesAgo = self::DAYS * 24 * 60; $minutesAgo >= 0; $minutesAgo -= self::SAMPLE_MINUTES) {
            $at = $now->copy()->subMinutes($minutesAgo);
            $hour = (int) $at->format('G');
            $minuteOfDay = $hour * 60 + (int) $at->format('i');
            $dateKey = $at->toDateString();
            $voltage = 230 + (mt_rand(-15, 15) / 10);

            foreach ($channels as $index => $channel) {
                $definition = self::CHANNELS[$index];
                $power = $this->powerFor($definition, $hour, $minuteOfDay);
                $current = $voltage > 0 ? $power / $voltage : 0.0;
                $pf = $definition['profile'] === 'solar' ? 0.99 : 0.92 + (mt_rand(-30, 30) / 1000);

                $rows[] = [
                    'device_id' => $device->id,
                    'channel_id' => $channel->id,
                    'voltage' => round($voltage, 3),
                    'current' => round($current, 4),
                    'power' => round($power, 3),
                    'power_factor' => round(min(1, max(0.7, $pf)), 4),
                    'energy_wh' => round(($power / 60) * self::SAMPLE_MINUTES, 3),
                    'min_voltage' => round($voltage - 1.2, 3),
                    'max_voltage' => round($voltage + 1.2, 3),
                    'min_current' => round(max(0, $current - 0.2), 4),
                    'max_current' => round($current + 0.2, 4),
                    'recorded_at' => $at,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $deltaKwh = ($power / 1000) * (self::SAMPLE_MINUTES / 60);
                $hourKey = $channel->id.'|'.$dateKey.'|'.$hour;

                if (! isset($hourlyBuckets[$hourKey])) {
                    $hourlyBuckets[$hourKey] = [
                        'channel_id' => $channel->id,
                        'date' => $dateKey,
                        'hour' => $hour,
                        'sum_power' => 0.0,
                        'count' => 0,
                        'max_power' => 0.0,
                        'energy_kwh' => 0.0,
                    ];
                }

                $hourlyBuckets[$hourKey]['sum_power'] += $power;
                $hourlyBuckets[$hourKey]['count']++;
                $hourlyBuckets[$hourKey]['max_power'] = max($hourlyBuckets[$hourKey]['max_power'], $power);
                $hourlyBuckets[$hourKey]['energy_kwh'] += $deltaKwh;

                $dayKey = $channel->id.'|'.$dateKey;

                if (! isset($dailyBuckets[$dayKey])) {
                    $dailyBuckets[$dayKey] = [
                        'channel_id' => $channel->id,
                        'date' => $dateKey,
                        'sum_power' => 0.0,
                        'count' => 0,
                        'peak_power' => 0.0,
                        'energy_kwh' => 0.0,
                    ];
                }

                $dailyBuckets[$dayKey]['sum_power'] += $power;
                $dailyBuckets[$dayKey]['count']++;
                $dailyBuckets[$dayKey]['peak_power'] = max($dailyBuckets[$dayKey]['peak_power'], $power);
                $dailyBuckets[$dayKey]['energy_kwh'] += $deltaKwh;
            }

            if (count($rows) >= 900) {
                Measurement::query()->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            Measurement::query()->insert($rows);
        }

        foreach ($hourlyBuckets as $bucket) {
            EnergyHourly::query()->create([
                'device_id' => $device->id,
                'channel_id' => $bucket['channel_id'],
                'date' => $bucket['date'],
                'hour' => $bucket['hour'],
                'avg_power' => round($bucket['sum_power'] / max(1, $bucket['count']), 3),
                'max_power' => round($bucket['max_power'], 3),
                'sample_count' => $bucket['count'],
                'energy_kwh' => round($bucket['energy_kwh'], 6),
            ]);
        }

        foreach ($dailyBuckets as $bucket) {
            EnergyDaily::query()->create([
                'device_id' => $device->id,
                'channel_id' => $bucket['channel_id'],
                'date' => $bucket['date'],
                'energy_kwh' => round($bucket['energy_kwh'], 6),
                'peak_power' => round($bucket['peak_power'], 3),
                'sample_count' => $bucket['count'],
                'avg_power' => round($bucket['sum_power'] / max(1, $bucket['count']), 3),
            ]);
        }

        $device->forceFill([
            'status' => DeviceStatus::Online,
            'last_seen_at' => $now,
            'wifi_rssi' => -52,
        ])->save();
    }

    /**
     * Instantaneous power (W) for a channel profile at a given time of day.
     *
     * @param  array{name: string, type: ChannelType, base_w: float, profile: string}  $definition
     */
    private function powerFor(array $definition, int $hour, int $minuteOfDay): float
    {
        $factor = match ($definition['profile']) {
            // Night trough, morning ramp, midday plateau, evening peak.
            'cooling' => match (true) {
                $hour < 6 => 0.35,
                $hour < 9 => 0.7,
                $hour < 17 => 0.95,
                $hour < 21 => 1.15,
                default => 0.55,
            },
            'lighting' => match (true) {
                $hour < 5 => 0.15,
                $hour < 8 => 0.55,
                $hour < 17 => 0.25,
                $hour < 22 => 1.0,
                default => 0.6,
            },
            // Compressor cycles on and off every half hour.
            'cycling' => intdiv($minuteOfDay, 30) % 2 === 0 ? 1.0 : 0.12,
            'morning_evening' => match (true) {
                $hour >= 6 && $hour < 8 => 1.0,
                $hour >= 19 && $hour < 21 => 1.0,
                $hour >= 8 && $hour < 19 => 0.15,
                default => 0.05,
            },
            'overnight' => ($hour >= 23 || $hour < 5) ? 1.0 : 0.02,
            'workday' => match (true) {
                $hour < 8 => 0.1,
                $hour < 9 => 0.6,
                $hour < 17 => 1.0,
                $hour < 19 => 0.5,
                default => 0.15,
            },
            'constant' => 1.0,
            // Bell curve between sunrise (06:00) and sunset (18:00).
            'solar' => ($hour >= 6 && $hour < 18)
                ? sin(M_PI * ($minuteOfDay - 360) / 720)
                : 0.0,
            'grid' => match (true) {
                $hour < 6 => 0.5,
                $hour < 17 => 0.8,
                $hour < 22 => 1.0,
                default => 0.65,
            },
            default => 1.0,
        };

        $noise = mt_rand(-80, 80) / 1000;
        $power = $definition['base_w'] * $factor * (1 + $noise);

        return max(0.0, $power);
    }
}
