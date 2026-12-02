<?php

namespace App\Http\Resources\Api\V1\Category;

use App\Http\Resources\Api\V1\BaseApiResource;
use App\Http\Resources\Api\V1\File\StoredFileResource;
use Illuminate\Http\Request;

class CategoryResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'status' => $this->status,
            'sort_order' => $this->sort_order,
            'image' => $this->whenLoaded(
                'image',
                fn () => $this->image ? StoredFileResource::make($this->image)->resolve($request) : null,
            ),
            'children' => CategoryResource::collection($this->whenLoaded('childrenRecursive')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
