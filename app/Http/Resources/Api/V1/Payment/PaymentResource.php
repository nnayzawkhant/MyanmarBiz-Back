<?php

namespace App\Http\Resources\Api\V1\Payment;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Http\Resources\Api\V1\File\StoredFileResource;
use App\Support\CartMoney;
use Illuminate\Http\Request;

class PaymentResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'method' => $this->method,
            'method_label' => $this->customer_payment_method_label,
            'status' => $this->status->value,
            'requires_proof' => (bool) ($this->customer_requires_proof ?? $this->requires_proof ?? false),
            'can_submit_proof' => (bool) ($this->customer_can_submit_proof ?? false),
            'instructions' => $this->customer_payment_instructions,
            'currency' => $this->currency,
            'amount' => $this->amount,
            'cod_collected_amount' => $this->cod_collected_amount,
            'cod_amount_due' => $this->whenLoaded('order', function (): string {
                $totalCents = CartMoney::toCents((string) $this->order->total);
                $advanceCents = $this->method === 'cash_on_delivery'
                    ? 0
                    : CartMoney::toCents((string) $this->amount);
                $collectedCents = CartMoney::toCents((string) $this->cod_collected_amount);

                return CartMoney::fromCents(max(0, $totalCents - $advanceCents - $collectedCents));
            }),
            'cod_collected_at' => $this->cod_collected_at?->toISOString(),
            'cod_collector' => $this->whenLoaded('codCollector', fn (): ?array => $this->codCollector ? [
                'id' => $this->codCollector->id,
                'name' => $this->codCollector->name,
            ] : null),
            'transaction_reference' => $this->transaction_reference,
            'customer_note' => $this->customer_note,
            'rejection_reason' => $this->status->value === 'rejected' ? $this->shop_note : null,
            'shop_note' => $this->when(
                $request->user()?->hasPermission('payments.view', $this->order?->shop) ?? false,
                $this->shop_note,
            ),
            'verified_at' => $this->verified_at?->toISOString(),
            'paid_at' => $this->paid_at?->toISOString(),
            'proofs' => $this->whenLoaded(
                'proofs',
                fn (): array => $this->proofs->map(fn ($proof): array => [
                    'id' => $proof->id,
                    'transaction_reference' => $proof->transaction_reference,
                    'note' => $proof->note,
                    'file' => $proof->file
                        ? [
                            ...StoredFileResource::make($proof->file)->resolve($request),
                            'download_url' => url('/api/v1/files/'.$proof->file->getKey()),
                        ]
                        : null,
                    'created_at' => $proof->created_at?->toISOString(),
                ])->all(),
            ),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
