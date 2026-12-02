<?php

namespace App\Http\Resources\Api\V1\POS;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class PosCashMovementResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'direction' => $this->direction,
            'amount' => $this->amount,
            'reason' => $this->reason,
            'recorder' => $this->whenLoaded('recorder', fn (): array => [
                'id' => $this->recorder->id,
                'name' => $this->recorder->name,
            ]),
            'recorded_at' => $this->recorded_at?->toISOString(),
        ];
    }
}
