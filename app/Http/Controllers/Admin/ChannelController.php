<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ChannelType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DestroyChannelRequest;
use App\Http\Requests\Admin\StoreChannelRequest;
use App\Http\Requests\Admin\UpdateChannelRequest;
use App\Models\Device;
use App\Models\MonitoringChannel;
use App\Models\User;
use App\Services\Dashboards\BuildsEnergyDashboard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    public function index(Request $request, BuildsEnergyDashboard $dashboard): Response
    {
        /** @var User $user */
        $user = $request->user();
        $device = $this->resolveManagedDevice($user, $request->string('device')->toString() ?: null);

        return Inertia::render('channels/index', [
            'device' => $device ? [
                'id' => $device->id,
                'name' => $device->name ?? $device->device_uuid,
                'device_uuid' => $device->device_uuid,
                'status' => $device->isEffectivelyOnline() ? 'online' : 'offline',
                'status_label' => $device->isEffectivelyOnline() ? 'Online' : 'Offline',
            ] : null,
            'devices' => $this->managedDeviceOptions($user),
            'channels' => $dashboard->channels($device),
        ]);
    }

    public function store(StoreChannelRequest $request): RedirectResponse
    {
        $data = $request->validated();

        MonitoringChannel::query()->create([
            'device_id' => $data['device_id'],
            'name' => $data['name'],
            'ct_input' => $data['ct_input'] ?? null,
            'type' => ChannelType::AcPower,
            'ct_ratio' => 100,
            'calibration_factor' => 1,
            'enabled' => $data['enabled'] ?? true,
        ]);

        $device = Device::query()->findOrFail($data['device_id']);

        return redirect()
            ->route('channels.index', ['device' => $device->device_uuid])
            ->with('success', 'Channel created.');
    }

    public function update(UpdateChannelRequest $request, MonitoringChannel $channel): RedirectResponse
    {
        $data = $request->validated();

        $channel->update([
            'name' => $data['name'],
            'ct_input' => array_key_exists('ct_input', $data) ? $data['ct_input'] : $channel->ct_input,
            'enabled' => array_key_exists('enabled', $data) ? $data['enabled'] : $channel->enabled,
        ]);

        return back()->with('success', 'Channel updated.');
    }

    public function destroy(DestroyChannelRequest $request, MonitoringChannel $channel): RedirectResponse
    {
        $deviceUuid = $channel->device->device_uuid;
        $channel->delete();

        return redirect()
            ->route('channels.index', ['device' => $deviceUuid])
            ->with('success', 'Channel deleted.');
    }

    /**
     * @return list<array{id: int, name: string, device_uuid: string, status: string, status_label: string}>
     */
    private function managedDeviceOptions(User $user): array
    {
        return $this->managedDevicesQuery($user)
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

    private function resolveManagedDevice(User $user, ?string $deviceUuid): ?Device
    {
        $query = $this->managedDevicesQuery($user)->with(['site.company', 'channels']);

        if ($deviceUuid !== null && $deviceUuid !== '') {
            $matched = (clone $query)->where('device_uuid', $deviceUuid)->first();

            if ($matched !== null) {
                return $matched;
            }
        }

        return $query->first();
    }

    /**
     * @return Builder<Device>
     */
    private function managedDevicesQuery(User $user)
    {
        return Device::query()
            ->claimedInPanel($user)
            ->orderBy('id');
    }
}
