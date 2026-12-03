<?php

namespace App\Http\Requests\Admin;

use App\Models\Device;
use Illuminate\Foundation\Http\FormRequest;

class ManageDeviceClaimCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        /** @var Device $device */
        $device = $this->route('device');

        return $user->canManageClaimCode($device);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
