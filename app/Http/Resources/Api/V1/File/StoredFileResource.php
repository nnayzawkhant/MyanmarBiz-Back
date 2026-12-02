<?php

namespace App\Http\Resources\Api\V1\File;

use App\Enums\FileVisibility;
use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class StoredFileResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        $public = $this->visibility === FileVisibility::Public;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'original_name' => $this->original_name,
            'filename' => $this->filename,
            'mime_type' => $this->mime_type,
            'extension' => $this->extension,
            'size' => $this->size,
            'visibility' => $this->visibility->value,
            'category' => $this->category->value,
            'url' => $public ? Storage::disk($this->disk)->url($this->path) : null,
            'thumbnail_url' => $public && isset($this->metadata['thumbnail_path'])
                ? Storage::disk($this->disk)->url($this->metadata['thumbnail_path'])
                : null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
