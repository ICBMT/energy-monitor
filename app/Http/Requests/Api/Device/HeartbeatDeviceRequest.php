<?php

namespace App\Http\Requests\Api\Device;

use Illuminate\Foundation\Http\FormRequest;

class HeartbeatDeviceRequest extends FormRequest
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
            'wifi_rssi' => ['sometimes', 'nullable', 'integer', 'between:-100,0'],
            'firmware_version' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
