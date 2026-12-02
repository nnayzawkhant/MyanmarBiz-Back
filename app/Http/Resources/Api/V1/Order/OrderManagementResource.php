<?php

namespace App\Http\Resources\Api\V1\Order;

use App\Enums\OrderStatus;
use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrderManagementResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'shop' => $this->whenLoaded('shop', fn (): ?array => $this->shop ? [
                'id' => $this->shop->id,
                'name' => $this->shop->name,
                'slug' => $this->shop->slug,
            ] : null),
            'order_number' => $this->order_number,
            'status' => $this->status->value,
            'can_customer_cancel' => Gate::forUser($request->user())->allows('customerOrder.cancel', $this->resource)
                && in_array($this->status, [
                    OrderStatus::Pending,
                    OrderStatus::Confirmed,
                    OrderStatus::Processing,
                    OrderStatus::ReadyToShip,
                ], true),
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'payment' => $this->whenLoaded('payment', fn (): ?array => $this->payment ? [
                'id' => $this->payment->id,
                'status' => $this->payment->status->value,
                'amount' => $this->payment->amount,
                'requires_proof' => (bool) $this->payment->requires_proof,
                'cod_collected_amount' => $this->payment->cod_collected_amount,
            ] : null),
            'currency' => $this->currency,
            'pricing' => [
                'subtotal' => $this->subtotal,
                'discount' => $this->discount_total,
                'shipping_fee' => $this->shipping_fee,
                'tax' => $this->tax_total,
                'grand_total' => $this->total,
                'discount_code' => $this->discount_code,
            ],
            'shipping_address' => $this->shipping_address,
            'customer' => [
                'id' => $this->customer_id,
                'name' => $this->customer_name,
                'phone' => $this->customer_phone,
                'email' => $this->customer_email,
            ],
            'customer_note' => $this->customer_note,
            'items' => $this->whenLoaded(
                'items',
                fn () => OrderItemSnapshotResource::collection($this->items),
            ),
            'status_history' => $this->whenLoaded(
                'statusHistories',
                fn () => OrderStatusHistoryResource::collection($this->statusHistories),
            ),
            'placed_at' => $this->placed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
