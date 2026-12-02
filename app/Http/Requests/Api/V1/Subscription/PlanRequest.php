<?php

namespace App\Http\Requests\Api\V1\Subscription;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Rule;

class PlanRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'string', 'max:120', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('subscription_plans', 'slug')->whereNull('deleted_at')->ignore($this->route('plan'))],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'currency' => ['sometimes', 'required', 'string', 'size:3', 'alpha'],
            'billing_interval' => ['sometimes', Rule::in(['monthly', 'yearly'])],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'features' => ['required', 'array', 'min:1', 'max:100'],
            'features.*' => ['required', 'nullable'],
            'features.*.value' => ['sometimes', 'nullable'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            foreach ($this->input('features', []) as $key => $value) {
                if (! is_string($key) || ! preg_match('/\A[a-z][a-z0-9_]{0,79}\z/', $key)) {
                    $validator->errors()->add("features.{$key}", 'Feature keys must be lowercase identifiers.');
                }
                if (is_array($value) || is_object($value) || is_resource($value)) {
                    $validator->errors()->add("features.{$key}", 'Feature values must be scalar or null.');
                }
            }
        });
    }
}
