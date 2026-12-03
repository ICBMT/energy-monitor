<?php

namespace App\Http\Requests\Api\Device;

use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class StoreMeasurementBatchRequest extends FormRequest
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
            'batch_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'recorded_at' => ['sometimes', 'nullable', 'date'],
            'voltage' => ['sometimes', 'nullable', 'numeric'],
            'firmware_version' => ['sometimes', 'nullable', 'string', 'max:50'],
            'wifi_rssi' => ['sometimes', 'nullable', 'integer', 'between:-100,0'],
            'readings' => ['required', 'array', 'min:1', 'max:16'],
            'readings.*' => ['required', 'array'],
            'readings.*.channel_id' => ['sometimes', 'nullable', 'integer'],
            'readings.*.ct_input' => ['sometimes', 'nullable', 'integer', 'between:1,'.$maxCt],
            'readings.*.channel_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'readings.*.voltage' => ['sometimes', 'nullable', 'numeric'],
            'readings.*.current' => ['sometimes', 'nullable', 'numeric'],
            'readings.*.power' => ['sometimes', 'nullable', 'numeric'],
            'readings.*.power_factor' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'readings.*.energy_wh' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'readings.*.min_voltage' => ['sometimes', 'nullable', 'numeric'],
            'readings.*.max_voltage' => ['sometimes', 'nullable', 'numeric'],
            'readings.*.min_current' => ['sometimes', 'nullable', 'numeric'],
            'readings.*.max_current' => ['sometimes', 'nullable', 'numeric'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validateRecordedAt($validator);
                $this->validateReadingsAddressed($validator);
            },
        ];
    }

    private function validateRecordedAt(Validator $validator): void
    {
        $value = $this->input('recorded_at');

        if (! is_string($value) || $value === '') {
            return;
        }

        try {
            $recordedAt = Carbon::parse($value);
        } catch (\Throwable) {
            return; // the "date" rule reports this
        }

        $maxFuture = max(0, (int) config('energy.max_future_seconds', 300));
        $maxPastDays = max(1, (int) config('energy.max_backfill_days', 30));

        if ($recordedAt->gt(now()->addSeconds($maxFuture))) {
            $validator->errors()->add('recorded_at', 'recorded_at is ahead of the server clock. Check the clock on the computer that runs the bridge.');
        }

        if ($recordedAt->lt(now()->subDays($maxPastDays))) {
            $validator->errors()->add('recorded_at', "recorded_at is older than the {$maxPastDays}-day backfill window.");
        }
    }

    private function validateReadingsAddressed(Validator $validator): void
    {
        $readings = $this->input('readings');

        if (! is_array($readings)) {
            return;
        }

        foreach ($readings as $index => $reading) {
            if (! is_array($reading)) {
                continue;
            }

            $addressed = ! empty($reading['channel_id'])
                || ! empty($reading['ct_input'])
                || ! empty($reading['channel_name']);

            if (! $addressed) {
                $validator->errors()->add("readings.{$index}.ct_input", 'Each reading needs channel_id, ct_input or channel_name.');
            }
        }
    }
}
