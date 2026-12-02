<?php

namespace App\Http\Requests\Api\V1\Subscription;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\SubscriptionPlan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SubscribeRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:150'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('payment_reference'))) {
            $this->merge(['payment_reference' => trim($this->input('payment_reference'))]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $plan = SubscriptionPlan::query()->available()->find($this->integer('plan_id'));

            if (! $plan || (float) $plan->price <= 0) {
                return;
            }

            $availableMethods = collect(config('platform_billing.payment_methods', []))
                ->filter(fn (array $method): bool => filled($method['account_name'] ?? null)
                    && filled($method['account_number'] ?? null))
                ->pluck('code')
                ->all();

            if (! in_array($this->input('payment_method'), $availableMethods, true)) {
                $validator->errors()->add('payment_method', 'Choose a configured payment method.');
            }

            if (! filled($this->input('payment_reference'))) {
                $validator->errors()->add('payment_reference', 'Enter the transaction reference after paying.');
            }
        });
    }
}
