<?php

namespace App\Http\Requests\Admin;

use App\Models\Device;
use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $deviceId = $this->input('device_id');

        if ($deviceId === null) {
            return true;
        }

        $device = Device::query()->find($deviceId);

        // Missing devices are rejected by validation (422), not authorization (403).
        if ($device === null) {
            return true;
        }

        return $user->canManageDevice($device);
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('ct_input') && $this->input('ct_input') === '') {
            $this->merge(['ct_input' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $deviceId = (int) $this->input('device_id');

        return [
            'device_id' => ['required', 'integer', 'exists:devices,id'],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('monitoring_channels', 'name')
                    ->where(fn ($query) => $query->where('device_id', $deviceId)),
            ],
            'ct_input' => [
                'nullable',
                'integer',
                'between:1,'.MonitoringChannel::MAX_CT_INPUTS,
                Rule::unique('monitoring_channels', 'ct_input')
                    ->where(fn ($query) => $query->where('device_id', $deviceId)),
            ],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ct_input.between' => 'The CT input must be between 1 and '.MonitoringChannel::MAX_CT_INPUTS.'.',
            'ct_input.unique' => 'This CT input is already assigned to another channel on this device.',
            'name.unique' => 'A channel with this name already exists on this device.',
        ];
    }
}
