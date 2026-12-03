<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClaimDeviceRequest;
use App\Http\Requests\Admin\ManageDeviceClaimCodeRequest;
use App\Http\Requests\Admin\ManageOwnedDeviceRequest;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use App\Services\Dashboards\ClearsEnergyHistory;
use App\Services\Devices\ManagesDeviceCredentials;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DeviceController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $devices = $this->managedDevicesQuery($user)
            ->with(['site.company'])
            ->orderByDesc('claimed_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Device $device) => $this->presentDeviceSummary($device))
            ->values()
            ->all();

        return Inertia::render('devices/index', [
            'devices' => $devices,
            'sites' => $this->managedSites($user),
        ]);
    }

    public function show(Request $request, Device $device): Response
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->canManageDevice($device), 403);

        $device->load(['site.company', 'credentialAudits' => fn ($q) => $q->with('user')->latest('created_at')->limit(50)]);

        return Inertia::render('devices/show', [
            'device' => $this->presentDeviceDetail($device),
            'audits' => $device->credentialAudits->map(fn ($audit) => [
                'id' => $audit->id,
                'action' => $audit->action,
                'user' => $audit->user?->name,
                'ip_address' => $audit->ip_address,
                'meta' => $audit->meta,
                'created_at' => $audit->created_at?->toIso8601String(),
            ])->values()->all(),
            'sites' => $this->managedSites($user),
        ]);
    }

    public function store(
        ClaimDeviceRequest $request,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $request->ensureWithinRateLimits();

        try {
            $site = Site::query()->findOrFail($request->validated('site_id'));
            $device = $credentials->claim(
                $request->validated('claim_code'),
                $request->validated('name'),
                $site,
                $request->user(),
                $request,
            );
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 422) {
                throw ValidationException::withMessages([
                    'claim_code' => $exception->getMessage(),
                ]);
            }

            abort($exception->getStatusCode(), $exception->getMessage());
        }

        return redirect()
            ->route('devices.show', $device)
            ->with('success', 'Device claimed. Plug it in so it can activate and receive its token.');
    }

    public function revealClaimCode(
        ManageDeviceClaimCodeRequest $request,
        Device $device,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $code = $credentials->revealClaimCode($device, $request->user(), $request);

        return back()->with('revealed_secret', [
            'type' => 'claim_code',
            'device_id' => $device->id,
            'value' => $code,
        ]);
    }

    public function revealToken(
        ManageOwnedDeviceRequest $request,
        Device $device,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $token = $credentials->revealDeviceToken($device, $request->user(), $request);

        return back()->with('revealed_secret', [
            'type' => 'device_token',
            'device_id' => $device->id,
            'value' => $token,
        ]);
    }

    public function regenerateClaimCode(
        ManageDeviceClaimCodeRequest $request,
        Device $device,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $code = $credentials->regenerateClaimCode($device, $request->user(), $request);

        $redirect = $device->isClaimed()
            ? redirect()->route('devices.show', $device)
            : redirect()->route('devices.provision');

        return $redirect
            ->with('success', 'Claim code regenerated. The previous code no longer works.')
            ->with('revealed_secret', [
                'type' => 'claim_code',
                'device_id' => $device->id,
                'value' => $code,
                'warning' => 'The previous claim code no longer works. Update the sticker / share the new code for pairing.',
            ]);
    }

    public function regenerateToken(
        ManageOwnedDeviceRequest $request,
        Device $device,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $result = $credentials->regenerateToken($device, $request->user(), $request);

        return redirect()
            ->route('devices.show', $device)
            ->with('success', 'Token regenerated. The previous token remains valid for 24 hours until the device picks up the new one.')
            ->with('revealed_secret', [
                'type' => 'device_token',
                'device_id' => $device->id,
                'value' => $result['token'],
                'warning' => 'Waiting for the device to fetch config with the old token and switch to the new one.',
            ]);
    }

    public function release(
        ManageOwnedDeviceRequest $request,
        Device $device,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $credentials->release($device, $request->user(), $request);

        return redirect()
            ->route('devices.index')
            ->with('success', 'Device released. Channels were removed; claim it again before activation.');
    }

    public function clearData(
        ManageOwnedDeviceRequest $request,
        Device $device,
        ClearsEnergyHistory $clearsEnergyHistory,
    ): RedirectResponse {
        $clearsEnergyHistory->clearAll($device);

        return back()->with('success', 'All readings and history for this device were deleted. Channels and device settings were left unchanged.');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDeviceSummary(Device $device): array
    {
        $status = $device->pairingStatus();

        return [
            'id' => $device->id,
            'name' => $device->name,
            'device_uuid' => $device->device_uuid,
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'rotation_status' => $device->hasPendingRotation() ? 'waiting' : 'ok',
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'site' => $device->site ? [
                'id' => $device->site->id,
                'name' => $device->site->name,
                'company' => $device->site->company?->name,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDeviceDetail(Device $device): array
    {
        $status = $device->pairingStatus();

        return [
            'id' => $device->id,
            'name' => $device->name,
            'device_uuid' => $device->device_uuid,
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'credentials_status' => $device->credentialsStatus() === 'rotation_pending'
                ? 'rotation_pending'
                : ($device->credentialsStatus() === 'released' ? 'released' : 'ok'),
            'rotation_status' => $device->hasPendingRotation() ? 'waiting' : 'updated',
            'rotation_id' => $device->rotation_id,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'token_rotated_at' => $device->token_rotated_at?->toIso8601String(),
            'token_delivered_at' => $device->token_delivered_at?->toIso8601String(),
            'claimed_at' => $device->claimed_at?->toIso8601String(),
            'previous_token_expires_at' => $device->previous_token_expires_at?->toIso8601String(),
            'measurement_interval_seconds' => $device->measurementIntervalSeconds(),
            'claim_code_masked' => $this->mask($device->plainClaimCode()),
            'device_token_masked' => $this->mask($device->plainDeviceToken()),
            'site' => $device->site ? [
                'id' => $device->site->id,
                'name' => $device->site->name,
                'company' => $device->site->company?->name,
            ] : null,
        ];
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Pending activation',
            'active' => 'Active',
            'offline' => 'Offline',
            'released' => 'Released',
            default => 'Unclaimed',
        };
    }

    private function mask(string $value): string
    {
        if (strlen($value) <= 8) {
            return str_repeat('•', max(strlen($value), 6));
        }

        return substr($value, 0, 4).str_repeat('•', min(strlen($value) - 8, 28)).substr($value, -4);
    }

    /**
     * @return list<array{id: int, name: string, company: string|null}>
     */
    private function managedSites(User $user): array
    {
        $query = Site::query()->with('company')->orderBy('name');

        if ($user->company_id !== null) {
            $query->where('company_id', $user->company_id);
        }

        return $query->get()->map(fn (Site $site) => [
            'id' => $site->id,
            'name' => $site->name,
            'company' => $site->company?->name,
        ])->values()->all();
    }

    /**
     * @return Builder<Device>
     */
    private function managedDevicesQuery(User $user): Builder
    {
        return Device::query()->claimedInPanel($user);
    }
}
