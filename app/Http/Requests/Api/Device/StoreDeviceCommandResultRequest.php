<?php

namespace App\Http\Requests\Api\Device;

use App\Models\DeviceCommand;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceCommandResultRequest extends FormRequest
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
            'status' => ['required', 'string', Rule::in([DeviceCommand::STATUS_COMPLETED, DeviceCommand::STATUS_FAILED])],
            'output' => ['sometimes', 'array', 'max:200'],
            'output.*' => ['string', 'max:500'],
            'error' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
