<?php

namespace App\Http\Requests;

use App\Models\CmsSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCmsSettingsRequest extends FormRequest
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
            'settings' => ['required', 'array', 'min:1'],
            'settings.*.key' => ['required', 'string', 'max:100', 'exists:cms_settings,key'],
            'settings.*.value' => ['present', 'nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Enforce type-specific validation (hex colors and positive integers).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $items = $this->input('settings');
            if (! is_array($items)) {
                return;
            }

            $keys = array_values(array_filter(array_map(
                static fn ($item) => is_array($item) ? ($item['key'] ?? null) : null,
                $items,
            )));

            if ($keys === []) {
                return;
            }

            $typesByKey = CmsSetting::query()
                ->whereIn('key', $keys)
                ->pluck('value_type', 'key');

            foreach ($items as $index => $item) {
                if (! is_array($item) || ! isset($item['key'])) {
                    continue;
                }

                $key = (string) $item['key'];
                $type = $typesByKey->get($key);
                $rawValue = $item['value'] ?? null;
                $value = $rawValue === null ? '' : trim((string) $rawValue);

                if ($type === CmsSetting::TYPE_COLOR && ! preg_match('/^#[0-9A-Fa-f]{6}$/', $value)) {
                    $validator->errors()->add("settings.{$index}.value", 'Color settings must be a valid 6-digit hex code (e.g. #246BFD).');
                }

                if ($type === CmsSetting::TYPE_INTEGER) {
                    if (! preg_match('/^\d+$/', $value) || (int) $value < 1 || (int) $value > 3650) {
                        $validator->errors()->add("settings.{$index}.value", 'Numeric settings must be a whole number between 1 and 3650.');
                    }
                }
            }
        });
    }
}
