<?php

namespace App\Http\Requests\Api\Device;

use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;

class StoreCommissioningRequest extends FormRequest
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
        $maxCt = MonitoringChannel::MAX_CT_INPUTS;

        return [
            'captured_at' => ['sometimes', 'nullable', 'date'],
            'clip' => ['sometimes', 'boolean'],
            'mains' => ['sometimes', 'nullable', 'boolean'],
            'firmware' => ['sometimes', 'nullable', 'array'],
            'firmware.label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'firmware.voltage_pin' => ['sometimes', 'nullable', 'integer', 'between:0,48'],
            'firmware.ct_count' => ['sometimes', 'nullable', 'integer', 'between:1,'.$maxCt],
            'firmware.allowed_pins' => ['sometimes', 'nullable', 'array', 'max:16'],
            'firmware.allowed_pins.*' => ['integer', 'between:0,48', 'distinct'],

            'pins' => ['required', 'array', 'min:1', 'max:'.$maxCt],
            'pins.*.ct' => ['required', 'integer', 'between:1,'.$maxCt, 'distinct'],
            'pins.*.pin' => ['required', 'integer', 'between:0,48'],

            'calibration' => ['sometimes', 'nullable', 'array'],
            'calibration.voltage' => ['sometimes', 'nullable', 'numeric'],
            'calibration.channels' => ['sometimes', 'nullable', 'array', 'max:'.$maxCt],
            'calibration.channels.*.ct' => ['required', 'integer', 'between:1,'.$maxCt, 'distinct'],
            'calibration.channels.*.pin' => ['sometimes', 'nullable', 'integer', 'between:0,48'],
            'calibration.channels.*.a_per_mv' => ['sometimes', 'nullable', 'numeric'],
            'calibration.channels.*.zero_offset' => ['sometimes', 'nullable', 'numeric'],

            'raw' => ['sometimes', 'nullable', 'array', 'max:'.$maxCt],
            'raw.*.ct' => ['required', 'integer', 'between:1,'.$maxCt, 'distinct'],
            'raw.*.pin' => ['sometimes', 'nullable', 'integer', 'between:0,48'],
            'raw.*.level_mv' => ['sometimes', 'nullable', 'numeric'],
            'raw.*.ac_mv' => ['sometimes', 'nullable', 'numeric'],
            'raw.*.cov_zero' => ['sometimes', 'nullable', 'numeric'],
            'raw.*.noise' => ['sometimes', 'nullable', 'numeric'],
            'raw.*.connected' => ['sometimes', 'nullable', 'boolean'],
            'raw.*.load' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}
