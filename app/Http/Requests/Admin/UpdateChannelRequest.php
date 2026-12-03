<?php

namespace App\Http\Requests\Admin;

use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        /** @var MonitoringChannel $channel */
        $channel = $this->route('channel');

        return $user->canManageDevice($channel->device);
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
        /** @var MonitoringChannel $channel */
        $channel = $this->route('channel');

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('monitoring_channels', 'name')
                    ->ignore($channel->id)
                    ->where(fn ($query) => $query->where('device_id', $channel->device_id)),
            ],
            'ct_input' => [
                'nullable',
                'integer',
                'between:1,'.MonitoringChannel::MAX_CT_INPUTS,
                Rule::unique('monitoring_channels', 'ct_input')
                    ->ignore($channel->id)
                    ->where(fn ($query) => $query->where('device_id', $channel->device_id)),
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
