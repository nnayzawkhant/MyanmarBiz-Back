<?php

namespace App\Http\Resources\Api\V1\Customer;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class CustomerTagResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'color' => $this->color,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
