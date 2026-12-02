<?php

namespace App\Http\Requests\Api\V1\Customer;

use App\Http\Requests\Api\BaseApiRequest;
use App\Models\ShopCustomer;
use App\Services\Tenant\TenantContext;
use Illuminate\Validation\Rule;

class CustomerRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $shopId = app(TenantContext::class)->currentShopId();
        $customerId = $this->route('customer');
        $customer = $customerId
            ? ShopCustomer::query()->forShop($shopId)->findOrFail($customerId)
            : null;

        return [
            'shop_id' => ['prohibited'],
            'customer_code' => ['prohibited'],
            'user_id' => [
                $customer ? 'prohibited' : 'sometimes',
                'nullable',
                'integer',
                Rule::exists('users', 'id')->whereNull('deleted_at'),
            ],
            'name' => [$customer ? 'sometimes' : 'required', 'string', 'max:180'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:254'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'status' => ['sometimes', 'in:active,inactive'],
            'total_orders' => ['prohibited'],
            'total_spending' => ['prohibited'],
            'last_order_at' => ['prohibited'],
        ];
    }
}
