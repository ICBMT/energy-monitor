<?php

namespace App\Http\Requests\Admin;

use App\Models\Device;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDeviceReportingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        /** @var Device $device */
        $device = $this->route('device');

        return $user->canManageDevice($device) && $device->isClaimed();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'measurement_interval_seconds' => ['required', 'integer', 'between:10,3600'],
        ];
    }
}
