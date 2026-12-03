<?php

namespace App\Http\Requests\Admin;

use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;

class DestroyChannelRequest extends FormRequest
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

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
