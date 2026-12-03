<?php

namespace App\Http\Requests\Api\Device;

use Illuminate\Foundation\Http\FormRequest;

class RegisterDeviceRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:255'],
            'firmware_version' => ['sometimes', 'nullable', 'string', 'max:50'],
            'wifi_rssi' => ['sometimes', 'nullable', 'integer', 'between:-100,0'],
        ];
    }
}
