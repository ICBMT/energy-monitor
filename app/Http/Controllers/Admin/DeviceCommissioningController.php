<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreDeviceCommandRequest;
use App\Http\Requests\Admin\UpdateDeviceReportingRequest;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\MonitoringChannel;
use App\Models\User;
use App\Services\Devices\QueuesDeviceCommand;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DeviceCommissioningController extends Controller
{
    public function show(Request $request, Device $device, QueuesDeviceCommand $queue): Response
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->canManageDevice($device), 403);

        $queue->expireStale($device);

        $snapshot = $device->commissioning_snapshot;

        return Inertia::render('devices/commissioning', [
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'device_uuid' => $device->device_uuid,
                'status' => $device->pairingStatus(),
                'bridge_connected' => $device->isEffectivelyOnline(),
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'measurement_interval_seconds' => $device->measurementIntervalSeconds(),
                'site' => $device->site ? [
                    'id' => $device->site->id,
                    'name' => $device->site->name,
                    'company' => $device->site->company?->name,
                ] : null,
            ],
            'snapshot' => $snapshot,
            'snapshotAt' => $device->commissioning_at?->toIso8601String(),
            'allowedPins' => $this->allowedPins($snapshot),
            'voltagePin' => is_array($snapshot) ? ($snapshot['firmware']['voltage_pin'] ?? 4) : 4,
            'maxCtInputs' => MonitoringChannel::MAX_CT_INPUTS,
            'commands' => $device->commands()
                ->with('user')
                ->orderByDesc('requested_at')
                ->orderByDesc('id')
                ->limit(20)
                ->get()
                ->map(fn (DeviceCommand $command) => [
                    'id' => (int) $command->id,
                    'type' => $command->type,
                    'payload' => $command->payload,
                    'status' => $command->status,
                    'output' => $command->output,
                    'error' => $command->error,
                    'user' => $command->user?->name,
                    'requested_at' => $command->requested_at->toIso8601String(),
                    'completed_at' => $command->completed_at?->toIso8601String(),
                    'expires_at' => $command->expires_at->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function storeCommand(
        StoreDeviceCommandRequest $request,
        Device $device,
        QueuesDeviceCommand $queue,
    ): RedirectResponse {
        try {
            $queue->create(
                $device,
                $request->user(),
                (string) $request->validated('type'),
                $request->commandPayload(),
            );
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 429) {
                throw ValidationException::withMessages([
                    'type' => $exception->getMessage(),
                ]);
            }

            throw $exception;
        }

        return back()->with('success', 'Command queued. The bridge runs it on the meter within a few seconds.');
    }

    public function destroyCommand(
        Request $request,
        Device $device,
        DeviceCommand $command,
        QueuesDeviceCommand $queue,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->canManageDevice($device), 403);
        abort_unless((int) $command->device_id === (int) $device->id, 404);

        try {
            $queue->cancel($command);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 409) {
                return back()->with('error', $exception->getMessage());
            }

            throw $exception;
        }

        return back()->with('success', 'Command cancelled.');
    }

    public function updateReporting(
        UpdateDeviceReportingRequest $request,
        Device $device,
    ): RedirectResponse {
        $device->forceFill([
            'measurement_interval_seconds' => (int) $request->validated('measurement_interval_seconds'),
        ])->save();

        return back()->with('success', 'Reporting interval saved. The bridge picks it up on its next config fetch.');
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return list<int>
     */
    private function allowedPins(?array $snapshot): array
    {
        $pins = $snapshot['firmware']['allowed_pins'] ?? null;

        if (! is_array($pins) || $pins === []) {
            return StoreDeviceCommandRequest::DEFAULT_ALLOWED_PINS;
        }

        $pins = array_values(array_unique(array_map('intval', $pins)));
        sort($pins);

        return $pins;
    }
}
