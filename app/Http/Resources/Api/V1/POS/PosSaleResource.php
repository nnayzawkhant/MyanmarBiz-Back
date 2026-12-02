<?php

namespace App\Http\Resources\Api\V1\POS;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class PosSaleResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'receipt_number' => $this->receipt_number,
            'status' => $this->status,
            'customer' => $this->shopCustomer ? [
                'id' => $this->customer_id,
                'name' => $this->customer_name,
                'phone' => $this->customer_phone,
            ] : ($this->customer_name ? [
                'id' => null,
                'name' => $this->customer_name,
                'phone' => $this->customer_phone,
            ] : null),
            'cashier' => $this->whenLoaded('cashier', fn (): array => [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ]),
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'discount_code' => $this->discount_code,
            'discount_total' => $this->discount_total,
            'total' => $this->total,
            'items' => $this->whenLoaded('items', fn (): array => $this->items->map(fn ($item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'variant_id' => $item->product_variant_id,
                'product_name' => $item->product_name,
                'sku' => $item->sku,
                'barcode' => $item->barcode,
                'variant' => $item->variant_snapshot,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'discount' => $item->discount,
                'subtotal' => $item->subtotal,
            ])->all()),
            'payments' => $this->whenLoaded('payments', fn (): array => $this->payments->map(fn ($payment): array => [
                'kind' => $payment->kind,
                'method' => $payment->method,
                'amount' => $payment->amount,
                'amount_received' => $payment->amount_received ?? $payment->amount,
                'change_amount' => $payment->change_amount ?? '0.00',
                'reference' => $payment->reference,
                'recorded_at' => $payment->recorded_at?->toISOString(),
            ])->all()),
            'sold_at' => $this->sold_at?->toISOString(),
            'refunded_at' => $this->refunded_at?->toISOString(),
        ];
    }
}
