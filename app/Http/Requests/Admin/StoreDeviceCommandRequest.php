<?php

namespace App\Http\Requests\Admin;

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\MonitoringChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceCommandRequest extends FormRequest
{
    /**
     * CT-capable GPIOs of the reference sketch, used until the meter reports its own list.
     *
     * @var list<int>
     */
    public const DEFAULT_ALLOWED_PINS = [1, 2, 3, 5, 6, 7, 8, 9, 10];

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        /** @var Device $device */
        $device = $this->route('device');

        return $user->canManageDevice($device) && $device->isClaimed();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = (string) $this->input('type');
        $maxCt = MonitoringChannel::MAX_CT_INPUTS;
        $ctRule = ['nullable', 'integer', 'between:1,'.$maxCt];

        return [
            'type' => ['required', 'string', Rule::in(DeviceCommand::TYPES)],
            'ct' => [Rule::requiredIf(in_array($type, ['pin', 'calp'], true)), ...$ctRule],
            // 0 unassigns the channel; the voltage pin is never in the allowed list.
            'gpio' => [Rule::requiredIf($type === 'pin'), 'nullable', 'integer', Rule::in(array_merge([0], $this->allowedPins()))],
            'ct_a' => [Rule::requiredIf($type === 'swap'), ...$ctRule],
            'ct_b' => [Rule::requiredIf($type === 'swap'), ...$ctRule, 'different:ct_a'],
            'volts' => [Rule::requiredIf($type === 'calv'), 'nullable', 'numeric', 'between:50,400'],
            'watts' => [Rule::requiredIf($type === 'calp'), 'nullable', 'numeric', 'between:5,20000'],
        ];
    }

    /**
     * The arguments the bridge needs to build the serial command.
     *
     * @return array<string, int|float>
     */
    public function commandPayload(): array
    {
        return match ((string) $this->validated('type')) {
            'pin' => [
                'ct' => (int) $this->validated('ct'),
                'gpio' => (int) $this->validated('gpio'),
            ],
            'swap' => [
                'ct_a' => (int) $this->validated('ct_a'),
                'ct_b' => (int) $this->validated('ct_b'),
            ],
            'calv' => [
                'volts' => (float) $this->validated('volts'),
            ],
            'calp' => [
                'ct' => (int) $this->validated('ct'),
                'watts' => (float) $this->validated('watts'),
            ],
            default => [],
        };
    }

    /**
     * GPIOs the meter accepts for a CT, as reported in its last snapshot.
     *
     * @return list<int>
     */
    private function allowedPins(): array
    {
        $device = $this->route('device');
        $pins = $device instanceof Device
            ? ($device->commissioning_snapshot['firmware']['allowed_pins'] ?? null)
            : null;

        if (! is_array($pins) || $pins === []) {
            return self::DEFAULT_ALLOWED_PINS;
        }

        $pins = array_values(array_unique(array_map('intval', $pins)));
        sort($pins);

        return $pins;
    }
}
