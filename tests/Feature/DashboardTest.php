<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\EnergyDaily;
use App\Models\EnergyHourly;
use App\Models\Measurement;
use App\Models\MonitoringChannel;
use App\Models\Site;
use App\Models\User;
use App\Services\Dashboards\BuildsEnergyDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_authenticated_users_can_visit_the_dashboard(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard')->assertOk();
    }

    public function test_dashboard_defaults_to_the_oldest_device(): void
    {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        $oldest = Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => 'esp32-oldest-0001',
            'name' => 'Oldest Meter',
        ]);
        Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => 'esp32-newest-0002',
            'name' => 'Newest Meter',
        ]);

        MonitoringChannel::factory()->create(['device_id' => $oldest->id]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard/index')
                ->where('device.device_uuid', 'esp32-oldest-0001')
                ->has('devices', 2)
                ->has('power_chart')
                ->has('channel_cards')
            );
    }

    public function test_dashboard_can_filter_by_device_query_param(): void
    {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => 'esp32-oldest-0001',
            'name' => 'Oldest Meter',
        ]);
        $newer = Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => 'esp32-newest-0002',
            'name' => 'Newest Meter',
        ]);
        MonitoringChannel::factory()->create(['device_id' => $newer->id]);

        $this->actingAs($user)
            ->get('/dashboard?device=esp32-newest-0002')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('device.device_uuid', 'esp32-newest-0002')
                ->where('device.name', 'Newest Meter')
            );
    }

    public function test_live_endpoint_respects_device_query_param(): void
    {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => 'esp32-a',
        ]);
        $b = Device::factory()->create([
            'site_id' => $site->id,
            'device_uuid' => 'esp32-b',
            'name' => 'Meter B',
        ]);
        MonitoringChannel::factory()->create(['device_id' => $b->id]);

        $this->actingAs($user)
            ->getJson('/dashboard/live?device=esp32-b')
            ->assertOk()
            ->assertJsonPath('device.device_uuid', 'esp32-b')
            ->assertJsonStructure([
                'device',
                'devices',
                'channel_cards',
                'totals',
                'power_chart',
            ]);
    }

    public function test_home_dashboard_aggregates_two_enabled_channels(): void
    {
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);

        $bulb = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
            'enabled' => true,
        ]);
        $ac = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'AC',
            'ct_input' => 2,
            'enabled' => true,
        ]);
        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Spare',
            'ct_input' => null,
            'enabled' => false,
        ]);

        Measurement::query()->create([
            'device_id' => $device->id,
            'channel_id' => $bulb->id,
            'voltage' => 230,
            'current' => 0.4,
            'power' => 90,
            'power_factor' => 1,
            'energy_wh' => 5,
            'recorded_at' => now()->subMinutes(2),
        ]);
        Measurement::query()->create([
            'device_id' => $device->id,
            'channel_id' => $ac->id,
            'voltage' => 231,
            'current' => 5.2,
            'power' => 1200,
            'power_factor' => 0.95,
            'energy_wh' => 40,
            'recorded_at' => now()->subMinutes(1),
        ]);

        EnergyDaily::query()->create([
            'device_id' => $device->id,
            'channel_id' => $bulb->id,
            'date' => now()->toDateString(),
            'energy_kwh' => 0.5,
            'peak_power' => 100,
            'avg_power' => 80,
        ]);
        EnergyDaily::query()->create([
            'device_id' => $device->id,
            'channel_id' => $ac->id,
            'date' => now()->toDateString(),
            'energy_kwh' => 2.5,
            'peak_power' => 1500,
            'avg_power' => 900,
        ]);

        $payload = app(BuildsEnergyDashboard::class)->home($device);

        $this->assertCount(2, $payload['channel_cards']);
        $this->assertSame('Bulb', $payload['channel_cards'][0]['name']);
        $this->assertSame('AC', $payload['channel_cards'][1]['name']);
        $this->assertSame(90.0, $payload['channel_cards'][0]['power_w']);
        $this->assertSame(1200.0, $payload['channel_cards'][1]['power_w']);
        $this->assertSame(16.7, $payload['channel_cards'][0]['percent_of_total']);
        $this->assertSame(83.3, $payload['channel_cards'][1]['percent_of_total']);
        $this->assertSame('online', $payload['channel_cards'][0]['status']);
        $this->assertArrayHasKey('recorded_at', $payload['channel_cards'][0]);
        $this->assertTrue($payload['totals']['include_total']);
        $this->assertSame(1290.0, $payload['totals']['power_w']);
        $this->assertSame(3.0, $payload['totals']['today_energy_kwh']);
        $this->assertSame(230.0, $payload['totals']['voltage_v']);
        // Peak is highest minute-bucketed sum of channel powers today (90 and 1200 in separate minutes).
        $this->assertSame(1200.0, $payload['totals']['peak_power_today_w']);

        $this->assertCount(3, $payload['power_chart']['series']);
        $this->assertSame('Bulb', $payload['power_chart']['series'][0]['name']);
        $this->assertSame('AC', $payload['power_chart']['series'][1]['name']);
        $this->assertSame('Total', $payload['power_chart']['series'][2]['name']);
        $this->assertTrue($payload['power_chart']['include_total']);
        $this->assertNotEmpty($payload['power_chart']['points']);
    }

    public function test_each_ct_input_gets_its_own_color_on_dashboard_and_history(): void
    {
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);

        foreach (MonitoringChannel::ctInputs() as $ctInput) {
            MonitoringChannel::factory()->create([
                'device_id' => $device->id,
                'name' => 'Channel '.$ctInput,
                'ct_input' => $ctInput,
                'enabled' => true,
            ]);
        }

        $home = app(BuildsEnergyDashboard::class)->home($device);
        $history = app(BuildsEnergyDashboard::class)->history('today', device: $device);

        $this->assertCount(9, $home['channel_cards']);

        $colors = array_column($home['channel_cards'], 'color');
        $this->assertCount(9, array_unique($colors));

        foreach ($home['channel_cards'] as $card) {
            $this->assertSame(BuildsEnergyDashboard::ctColor($card['ct_input']), $card['color']);
        }

        // The same color is used for the channel on the dashboard chart and on every history chart.
        $cardsByName = collect($home['channel_cards'])->keyBy('name');
        $charts = [
            $home['power_chart'],
            $history['series']['power'],
            $history['series']['voltage'],
            $history['series']['current'],
            $history['series']['energy'],
        ];

        foreach ($charts as $chart) {
            foreach ($chart['series'] as $series) {
                if ($series['key'] === 'total') {
                    $this->assertSame(BuildsEnergyDashboard::TOTAL_COLOR, $series['color']);

                    continue;
                }

                $this->assertSame($cardsByName[$series['name']]['color'], $series['color']);
            }
        }

        $this->assertSame($colors, array_column($history['channels'], 'color'));
    }

    public function test_channel_color_follows_its_ct_input_not_its_position(): void
    {
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);

        $first = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'First',
            'ct_input' => 3,
            'enabled' => true,
        ]);
        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Second',
            'ct_input' => 7,
            'enabled' => true,
        ]);
        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Unassigned',
            'ct_input' => null,
            'enabled' => true,
        ]);

        $cards = collect(app(BuildsEnergyDashboard::class)->home($device)['channel_cards'])->keyBy('name');

        $this->assertSame(BuildsEnergyDashboard::ctColor(3), $cards['First']['color']);
        $this->assertSame(BuildsEnergyDashboard::ctColor(7), $cards['Second']['color']);
        $this->assertNotContains(
            $cards['Unassigned']['color'],
            [$cards['First']['color'], $cards['Second']['color']],
        );

        // Disabling another channel must not recolor the remaining ones.
        $first->update(['enabled' => false]);
        $device->refresh();

        $cards = collect(app(BuildsEnergyDashboard::class)->home($device)['channel_cards'])->keyBy('name');

        $this->assertArrayNotHasKey('First', $cards);
        $this->assertSame(BuildsEnergyDashboard::ctColor(7), $cards['Second']['color']);
        $this->assertNotSame(BuildsEnergyDashboard::ctColor(7), $cards['Unassigned']['color']);
    }

    public function test_history_energy_bars_come_from_hourly_aggregates(): void
    {
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);
        $bulb = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
        ]);
        $ac = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'AC',
            'ct_input' => 2,
        ]);

        EnergyHourly::query()->create([
            'device_id' => $device->id,
            'channel_id' => $bulb->id,
            'date' => now()->toDateString(),
            'hour' => 10,
            'avg_power' => 100,
            'max_power' => 120,
            'energy_kwh' => 0.1,
        ]);
        EnergyHourly::query()->create([
            'device_id' => $device->id,
            'channel_id' => $ac->id,
            'date' => now()->toDateString(),
            'hour' => 10,
            'avg_power' => 1000,
            'max_power' => 1200,
            'energy_kwh' => 1.0,
        ]);

        $payload = app(BuildsEnergyDashboard::class)->history('today', device: $device);

        $this->assertSame('hourly', $payload['series']['energy']['mode']);
        $this->assertCount(3, $payload['series']['energy']['series']);
        $this->assertCount(1, $payload['series']['energy']['points']);
        $this->assertEqualsWithDelta(0.1, $payload['series']['energy']['points'][0]['c_'.$bulb->id], 0.0001);
        $this->assertEqualsWithDelta(1.0, $payload['series']['energy']['points'][0]['c_'.$ac->id], 0.0001);
        $this->assertEqualsWithDelta(1.1, $payload['series']['energy']['points'][0]['total'], 0.0001);
    }

    public function test_history_can_filter_to_a_single_channel(): void
    {
        $site = Site::factory()->create();
        $device = Device::factory()->create(['site_id' => $site->id]);
        $bulb = MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'Bulb',
            'ct_input' => 1,
        ]);
        MonitoringChannel::factory()->create([
            'device_id' => $device->id,
            'name' => 'AC',
            'ct_input' => 2,
        ]);

        Measurement::query()->create([
            'device_id' => $device->id,
            'channel_id' => $bulb->id,
            'voltage' => 230,
            'current' => 0.5,
            'power' => 115,
            'power_factor' => 1,
            'energy_wh' => 10,
            'recorded_at' => now()->subMinutes(5),
        ]);

        $payload = app(BuildsEnergyDashboard::class)->history(
            'today',
            device: $device,
            channelId: $bulb->id,
        );

        $this->assertSame($bulb->id, $payload['channel_id']);
        $this->assertCount(1, $payload['series']['power']['series']);
        $this->assertSame('Bulb', $payload['series']['power']['series'][0]['name']);
        $this->assertFalse($payload['series']['power']['include_total']);
    }
}
