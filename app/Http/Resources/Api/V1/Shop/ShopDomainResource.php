<?php

namespace App\Http\Resources\Api\V1\Shop;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class ShopDomainResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'domain' => $this->domain,
            'type' => $this->type->value,
            'is_primary' => $this->is_primary,
            'status' => $this->status->value,
            'verified_at' => $this->verified_at?->toISOString(),
            'activated_at' => $this->activated_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
