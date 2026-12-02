<?php

namespace App\Http\Resources\Api\V1\Order;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class OrderStatusHistoryResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'from_status' => $this->from_status?->value,
            'to_status' => $this->to_status->value,
            'source' => $this->source,
            'note' => $this->note,
            'actor' => $this->whenLoaded('actor', fn (): ?array => $this->actor ? [
                'id' => $this->actor->id,
                'name' => $this->actor->name,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
