<?php

namespace App\Http\Requests\Api\Device;

use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;

class SyncDeviceChannelsRequest extends FormRequest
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
            'ct_inputs' => ['required', 'array', 'min:1', 'max:'.MonitoringChannel::MAX_CT_INPUTS],
            'ct_inputs.*' => ['required', 'integer', 'between:1,'.MonitoringChannel::MAX_CT_INPUTS, 'distinct'],
        ];
    }
}
