<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProvisionDeviceRequest;
use App\Models\Device;
use App\Models\User;
use App\Services\Devices\ManagesDeviceCredentials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DeviceProvisionController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->canProvisionDevices(), 403);

        $devices = Device::query()
            ->whereNull('company_id')
            ->whereNull('site_id')
            ->where('is_released', false)
            ->orderByDesc('id')
            ->get()
            ->map(fn (Device $device) => [
                'id' => $device->id,
                'device_uuid' => $device->device_uuid,
                'status' => $device->pairingStatus(),
                'status_label' => 'Unclaimed',
                'claim_code_masked' => $this->mask($device->plainClaimCode()),
                'created_at' => $device->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Inertia::render('devices/provision', [
            'devices' => $devices,
        ]);
    }

    public function store(
        ProvisionDeviceRequest $request,
        ManagesDeviceCredentials $credentials,
    ): RedirectResponse {
        $mode = $request->validated('mode');

        if ($mode === 'single') {
            $result = $credentials->provisionWithUuid(
                $request->validated('device_uuid'),
                $request->user(),
                $request,
            );

            /** @var Device $device */
            $device = $result['device'];

            return redirect()
                ->route('devices.provision')
                ->with('success', 'Device provisioned. Copy the claim code now — it is only shown once here.')
                ->with('revealed_secret', [
                    'type' => 'claim_code',
                    'device_id' => $device->id,
                    'value' => $result['claim_code'],
                    'warning' => 'Print or store this claim code on the device sticker. It will not be shown again unless you reveal or regenerate it.',
                ]);
        }

        $results = $mode === 'uuids'
            ? $credentials->provisionMany(
                deviceUuids: $request->parsedUuids(),
                user: $request->user(),
                request: $request,
            )
            : $credentials->provisionMany(
                count: (int) $request->validated('count'),
                uuidPrefix: $request->validated('prefix'),
                user: $request->user(),
                request: $request,
            );

        $csv = $credentials->stickerCsv($results);
        $filename = 'device-stickers-'.now()->format('Ymd-His').'.csv';
        $n = count($results);

        return redirect()
            ->route('devices.provision')
            ->with('success', "Provisioned {$n} device(s). Download the CSV for sticker printing.")
            ->with('sticker_csv', [
                'filename' => $filename,
                'content' => $csv,
            ]);
    }

    private function mask(string $value): string
    {
        if (strlen($value) <= 8) {
            return str_repeat('•', max(strlen($value), 6));
        }

        return substr($value, 0, 4).str_repeat('•', min(strlen($value) - 8, 28)).substr($value, -4);
    }
}
