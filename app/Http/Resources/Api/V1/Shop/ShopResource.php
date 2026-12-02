<?php

namespace App\Http\Resources\Api\V1\Shop;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Http\Resources\Api\V1\File\StoredFileResource;
use Illuminate\Http\Request;

class ShopResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'code' => $this->code,
            'logo_file_id' => $this->logo_file_id,
            'logo' => $this->whenLoaded(
                'logo',
                fn () => $this->logo ? StoredFileResource::make($this->logo)->resolve($request) : null,
            ),
            'status' => $this->status->value,
            'description' => $this->description,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'city' => $this->city,
            'township' => $this->township,
            'state' => $this->state,
            'country' => $this->country,
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
