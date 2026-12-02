<?php

namespace App\Http\Resources\Api\V1\Inventory;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class InventoryTransactionResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'inventory_id' => $this->inventory_id,
            'product_id' => $this->product_id,
            'product_variant_id' => $this->product_variant_id,
            'type' => $this->type->value,
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id,
            'quantity_before' => $this->quantity_before,
            'quantity_change' => $this->quantity_change,
            'quantity_after' => $this->quantity_after,
            'reserved_quantity_before' => $this->reserved_quantity_before,
            'reserved_quantity_change' => $this->reserved_quantity_change,
            'reserved_quantity_after' => $this->reserved_quantity_after,
            'reason' => $this->reason,
            'user' => $this->whenLoaded('user', fn (): ?array => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ] : null),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->product ? [
                'name' => $this->product->name,
                'sku' => $this->product->sku,
            ] : null),
            'variant' => $this->whenLoaded('variant', fn (): ?array => $this->variant ? [
                'sku' => $this->variant->sku,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
