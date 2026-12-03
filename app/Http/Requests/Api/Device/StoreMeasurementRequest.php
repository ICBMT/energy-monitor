<?php

namespace App\Http\Requests\Api\Device;

use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;

class StoreMeasurementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'channel_id' => ['sometimes', 'integer'],
            'ct_input' => ['sometimes', 'integer', 'between:1,'.MonitoringChannel::MAX_CT_INPUTS],
            'channel_name' => ['sometimes', 'string', 'max:255'],
            'voltage' => ['sometimes', 'nullable', 'numeric'],
            'current' => ['sometimes', 'nullable', 'numeric'],
            'power' => ['sometimes', 'nullable', 'numeric'],
            'power_factor' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'energy_wh' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'min_voltage' => ['sometimes', 'nullable', 'numeric'],
            'max_voltage' => ['sometimes', 'nullable', 'numeric'],
            'min_current' => ['sometimes', 'nullable', 'numeric'],
            'max_current' => ['sometimes', 'nullable', 'numeric'],
            'recorded_at' => ['sometimes', 'nullable', 'date'],
            'wifi_rssi' => ['sometimes', 'nullable', 'integer', 'between:-100,0'],
            'firmware_version' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
