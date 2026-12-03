<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProvisionDeviceRequest extends FormRequest
{
    public const MAX_BULK = 200;

    public const UUID_REGEX = '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/';

    public function authorize(): bool
    {
        return $this->user()?->canProvisionDevices() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $mode = $this->input('mode', 'single');

        return [
            'mode' => ['required', Rule::in(['single', 'count', 'uuids'])],
            'device_uuid' => [
                Rule::requiredIf($mode === 'single'),
                'nullable',
                'string',
                'max:191',
                'regex:'.self::UUID_REGEX,
                Rule::unique('devices', 'device_uuid'),
            ],
            'count' => [
                Rule::requiredIf($mode === 'count'),
                'nullable',
                'integer',
                'min:1',
                'max:'.self::MAX_BULK,
            ],
            'prefix' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]*$/'],
            'device_uuids' => [
                Rule::requiredIf($mode === 'uuids'),
                'nullable',
                'string',
                'max:20000',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'device_uuid.regex' => 'Use a device UUID like esp32-a4cb8fd9a204 (letters, numbers, dots, underscores, colons, hyphens).',
            'device_uuid.unique' => 'A device with that UUID already exists.',
            'prefix.regex' => 'Prefix may only contain letters, numbers, dots, underscores, colons, and hyphens.',
            'count.max' => 'You can provision at most '.self::MAX_BULK.' devices at once.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('mode') !== 'uuids') {
                return;
            }

            $uuids = $this->parsedUuids();

            if ($uuids === []) {
                $validator->errors()->add('device_uuids', 'Paste at least one device UUID (one per line).');

                return;
            }

            if (count($uuids) > self::MAX_BULK) {
                $validator->errors()->add(
                    'device_uuids',
                    'You can provision at most '.self::MAX_BULK.' devices at once.',
                );

                return;
            }

            $seen = [];
            foreach ($uuids as $index => $uuid) {
                if (! preg_match(self::UUID_REGEX, $uuid)) {
                    $validator->errors()->add(
                        'device_uuids',
                        'Invalid UUID on line '.($index + 1).': '.$uuid,
                    );

                    return;
                }

                $key = strtolower($uuid);
                if (isset($seen[$key])) {
                    $validator->errors()->add('device_uuids', 'Duplicate UUID in the list: '.$uuid);

                    return;
                }
                $seen[$key] = true;
            }

            $existing = \App\Models\Device::query()
                ->whereIn('device_uuid', $uuids)
                ->pluck('device_uuid')
                ->all();

            if ($existing !== []) {
                $validator->errors()->add(
                    'device_uuids',
                    'Already provisioned: '.implode(', ', array_slice($existing, 0, 5))
                        .(count($existing) > 5 ? '…' : ''),
                );
            }
        });
    }

    /**
     * @return list<string>
     */
    public function parsedUuids(): array
    {
        $raw = (string) $this->input('device_uuids', '');
        $parts = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_map(
            static fn (string $uuid): string => trim($uuid),
            $parts,
        ));
    }

    protected function prepareForValidation(): void
    {
        $mode = $this->input('mode', 'single');

        $merge = ['mode' => is_string($mode) ? $mode : 'single'];

        if ($this->has('device_uuid')) {
            $merge['device_uuid'] = trim((string) $this->input('device_uuid'));
        }

        if ($this->has('prefix') && $this->input('prefix') !== null && $this->input('prefix') !== '') {
            $merge['prefix'] = trim((string) $this->input('prefix'));
        }

        $this->merge($merge);
    }
}
