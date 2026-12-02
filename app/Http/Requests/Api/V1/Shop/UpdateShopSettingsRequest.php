<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Validator;

class UpdateShopSettingsRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'settings' => ['required', 'array', 'min:1', 'max:100'],
            'settings.*' => ['required', 'array:key,type,value'],
            'settings.*.key' => ['required', 'string', 'max:150', 'regex:/^[a-z][a-z0-9._-]*$/'],
            'settings.*.type' => ['required', 'string', 'in:string,integer,decimal,boolean,json'],
            'settings.*.value' => ['present'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $seenKeys = [];
                foreach ($this->input('settings', []) as $index => $setting) {
                    if (! is_array($setting) || ! array_key_exists('value', $setting)) {
                        continue;
                    }

                    $key = $setting['key'] ?? null;
                    if (is_string($key) && isset($seenKeys[$key])) {
                        $validator->errors()->add("settings.{$index}.key", 'Setting keys must be unique in a request.');
                    }
                    if (is_string($key)) {
                        $seenKeys[$key] = true;
                    }

                    $type = $setting['type'] ?? null;
                    $value = $setting['value'];
                    $valid = match ($type) {
                        'string' => is_string($value),
                        'integer' => filter_var($value, FILTER_VALIDATE_INT) !== false,
                        'decimal' => is_int($value)
                            || (is_string($value) && preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/', $value) === 1),
                        'boolean' => is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true),
                        'json' => is_array($value),
                        default => false,
                    };

                    if (! $valid) {
                        $validator->errors()->add(
                            "settings.{$index}.value",
                            'The setting value does not match its declared type.',
                        );
                    }

                    if (($setting['key'] ?? null) === 'checkout.payment_options') {
                        $this->validateCheckoutPaymentOptions($value, $index, $validator);
                    }
                }
            },
        ];
    }

    private function validateCheckoutPaymentOptions(mixed $options, int|string $index, Validator $validator): void
    {
        $field = "settings.{$index}.value";
        if (! is_array($options) || ! array_is_list($options) || count($options) < 1 || count($options) > 3) {
            $validator->errors()->add($field, 'Choose at least one valid checkout payment method.');

            return;
        }

        $seen = [];
        foreach ($options as $optionIndex => $option) {
            $optionField = "{$field}.{$optionIndex}";
            if (! is_array($option)) {
                $validator->errors()->add($optionField, 'Each payment option must be an object.');

                continue;
            }

            $code = $option['code'] ?? null;
            if (! in_array($code, ['cash_on_delivery', 'bank_transfer', 'deposit_cod'], true)) {
                $validator->errors()->add("{$optionField}.code", 'Choose a supported checkout payment method.');

                continue;
            }
            if (isset($seen[$code])) {
                $validator->errors()->add("{$optionField}.code", 'Payment methods must be unique.');
            }
            $seen[$code] = true;

            $label = $option['label'] ?? null;
            if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 80) {
                $validator->errors()->add("{$optionField}.label", 'Enter a payment method label up to 80 characters.');
            }

            $requiresProof = $option['requires_proof'] ?? null;
            $shouldRequireProof = $code !== 'cash_on_delivery';
            if ($requiresProof !== $shouldRequireProof) {
                $validator->errors()->add(
                    "{$optionField}.requires_proof",
                    $shouldRequireProof
                        ? 'Bank transfer payment methods must require payment proof.'
                        : 'Cash on delivery must not require payment proof.',
                );
            }

            if ($shouldRequireProof) {
                $instructions = $option['instructions'] ?? null;
                if (! is_string($instructions) || trim($instructions) === '' || mb_strlen($instructions) > 2000) {
                    $validator->errors()->add(
                        "{$optionField}.instructions",
                        'Enter bank transfer instructions up to 2000 characters.',
                    );
                }
            }

            if ($code === 'deposit_cod') {
                $percentage = $option['deposit_percentage'] ?? null;
                if (! is_string($percentage) && ! is_int($percentage) && ! is_float($percentage)) {
                    $validator->errors()->add("{$optionField}.deposit_percentage", 'Enter a deposit percentage from 1 to 100.');
                } elseif (! preg_match('/\A(?:[1-9]\d?|100)(?:\.\d{1,2})?\z/', (string) $percentage)) {
                    $validator->errors()->add("{$optionField}.deposit_percentage", 'Enter a deposit percentage from 1 to 100.');
                } elseif ((float) $percentage < 1 || (float) $percentage > 100) {
                    $validator->errors()->add("{$optionField}.deposit_percentage", 'Enter a deposit percentage from 1 to 100.');
                }
            } elseif (array_key_exists('deposit_percentage', $option)) {
                $validator->errors()->add(
                    "{$optionField}.deposit_percentage",
                    'Only deposit payment methods can specify a deposit percentage.',
                );
            }

            foreach (array_keys($option) as $key) {
                if (! in_array($key, ['code', 'label', 'requires_proof', 'instructions', 'deposit_percentage'], true)) {
                    $validator->errors()->add("{$optionField}.{$key}", 'This payment option field is not supported.');
                }
            }
        }
    }
}
