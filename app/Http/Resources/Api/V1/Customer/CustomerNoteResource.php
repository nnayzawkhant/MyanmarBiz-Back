<?php

namespace App\Http\Resources\Api\V1\Customer;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class CustomerNoteResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'note' => $this->note,
            'author' => $this->whenLoaded('author', fn (): ?array => $this->author ? [
                'id' => $this->author->id,
                'name' => $this->author->name,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
