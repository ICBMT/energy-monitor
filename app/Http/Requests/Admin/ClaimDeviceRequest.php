<?php

namespace App\Http\Requests\Admin;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClaimDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $siteId = $this->input('site_id');

        if ($siteId === null) {
            return true;
        }

        $site = Site::query()->find($siteId);

        if ($site === null) {
            return true;
        }

        if ($user->company_id === null) {
            return true;
        }

        return (int) $user->company_id === (int) $site->company_id;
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
        $user = $this->user();
        $siteExists = Rule::exists('sites', 'id');

        if ($user?->company_id !== null) {
            $siteExists->where('company_id', $user->company_id);
        }

        return [
            'claim_code' => ['required', 'string', 'min:6', 'max:16'],
            'name' => ['required', 'string', 'max:255'],
            'site_id' => ['required', 'integer', $siteExists],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function ensureWithinRateLimits(): void
    {
        $user = $this->user();
        $userKey = 'device-claim:user:'.($user?->id ?? 'guest');
        $ipKey = 'device-claim:ip:'.$this->ip();

        if (RateLimiter::tooManyAttempts($userKey, 5) || RateLimiter::tooManyAttempts($ipKey, 10)) {
            throw ValidationException::withMessages([
                'claim_code' => 'Too many claim attempts. Please wait and try again.',
            ]);
        }

        RateLimiter::hit($userKey, 60);
        RateLimiter::hit($ipKey, 60);
    }
}
