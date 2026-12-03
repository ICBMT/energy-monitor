<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class QueuesDeviceCommand
{
    /**
     * Commands that may be waiting for one meter at a time.
     */
    public const MAX_OPEN = 10;

    /**
     * Lines kept from a command's serial output.
     */
    public const MAX_OUTPUT_LINES = 200;

    /**
     * Queue a command for the bridge to run on the meter's serial link.
     *
     * @param  array<string, mixed>  $payload
     */
    public function create(Device $device, User $user, string $type, array $payload): DeviceCommand
    {
        $this->expireStale($device);

        $open = $device->commands()
            ->whereIn('status', [DeviceCommand::STATUS_PENDING, DeviceCommand::STATUS_DISPATCHED])
            ->count();

        if ($open >= self::MAX_OPEN) {
            throw new HttpException(429, 'Too many commands are waiting for this meter. Let them finish and try again.');
        }

        return $device->commands()->create([
            'user_id' => $user->id,
            'type' => $type,
            'payload' => $payload === [] ? null : $payload,
            'status' => DeviceCommand::STATUS_PENDING,
            'requested_at' => now(),
            'expires_at' => now()->addSeconds(DeviceCommand::TTL_SECONDS),
        ]);
    }

    /**
     * Hand the oldest runnable command to the bridge and mark it dispatched.
     *
     * A dispatched command that was never answered is offered again after a
     * short delay, so a bridge that crashed mid-command does not strand it.
     */
    public function nextFor(Device $device): ?DeviceCommand
    {
        $this->expireStale($device);

        return DB::transaction(function () use ($device) {
            $command = $device->commands()
                ->where(function ($query) {
                    $query->where('status', DeviceCommand::STATUS_PENDING)
                        ->orWhere(function ($query) {
                            $query->where('status', DeviceCommand::STATUS_DISPATCHED)
                                ->where('dispatched_at', '<', now()->subSeconds(DeviceCommand::REDISPATCH_SECONDS));
                        });
                })
                ->orderBy('requested_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($command === null) {
                return null;
            }

            $command->forceFill([
                'status' => DeviceCommand::STATUS_DISPATCHED,
                'dispatched_at' => now(),
            ])->save();

            return $command;
        });
    }

    /**
     * Record the serial output of a command the bridge ran.
     *
     * @param  list<string>  $output
     */
    public function complete(DeviceCommand $command, string $status, array $output, ?string $error): DeviceCommand
    {
        if (! in_array($status, [DeviceCommand::STATUS_COMPLETED, DeviceCommand::STATUS_FAILED], true)) {
            throw new HttpException(422, 'status must be completed or failed.');
        }

        $wasDispatched = $command->dispatched_at !== null;

        if (! $command->isOpen() && ! ($command->status === DeviceCommand::STATUS_EXPIRED && $wasDispatched)) {
            throw new HttpException(409, 'This command is already finished.');
        }

        $lines = array_slice(
            array_map(static fn ($line) => mb_substr((string) $line, 0, 500), $output),
            0,
            self::MAX_OUTPUT_LINES,
        );

        $command->forceFill([
            'status' => $status,
            'output' => $lines,
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'completed_at' => now(),
        ])->save();

        return $command;
    }

    public function cancel(DeviceCommand $command): void
    {
        if (! $command->isOpen()) {
            throw new HttpException(409, 'Only waiting commands can be cancelled.');
        }

        $command->forceFill([
            'status' => DeviceCommand::STATUS_EXPIRED,
            'error' => 'Cancelled in the panel.',
            'completed_at' => now(),
        ])->save();
    }

    /**
     * Expire commands the bridge never picked up in time.
     */
    public function expireStale(Device $device): int
    {
        return $device->commands()
            ->whereIn('status', [DeviceCommand::STATUS_PENDING, DeviceCommand::STATUS_DISPATCHED])
            ->where('expires_at', '<=', now())
            ->update([
                'status' => DeviceCommand::STATUS_EXPIRED,
                'error' => 'The meter did not pick this command up in time.',
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
