<?php

namespace App\Http\Resources\Api\V1\Cart;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Support\CartMoney;
use App\Support\InventoryQuantity;
use Illuminate\Http\Request;

class CartResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        $subtotals = $this->items->map(
            fn ($item): string => CartMoney::lineTotal((string) $item->unit_price, (string) $item->quantity),
        );

        return [
            'id' => $this->id,
            'currency' => $this->currency,
            'items' => CartItemResource::collection($this->items),
            'item_count' => $this->items->count(),
            'total_quantity' => InventoryQuantity::fromUnits(
                $this->items->sum(fn ($item): int => InventoryQuantity::toUnits((string) $item->quantity)),
            ),
            'subtotal' => CartMoney::sum($subtotals),
            'discount' => '0.00',
            'total' => CartMoney::sum($subtotals),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
