<?php

namespace App\Http\Requests\Api\Device;

use Illuminate\Foundation\Http\FormRequest;

class ActivateDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('claim_code')) {
            $this->merge([
                'claim_code' => strtoupper(preg_replace('/\s+/', '', (string) $this->input('claim_code')) ?? ''),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'device_uuid' => ['required', 'string', 'max:255'],
            // The sticker claim code proves the caller has physical access to the
            // meter, so a leaked device UUID alone can no longer fetch the token.
            'claim_code' => ['required', 'string', 'min:6', 'max:32'],
        ];
    }
}
