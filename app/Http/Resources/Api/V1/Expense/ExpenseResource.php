<?php

namespace App\Http\Resources\Api\V1\Expense;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class ExpenseResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->whenLoaded('category', fn (): array => [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'slug' => $this->category->slug,
            ]),
            'title' => $this->title,
            'amount' => $this->amount,
            'expense_date' => $this->expense_date?->toDateString(),
            'payment_method' => $this->payment_method,
            'description' => $this->description,
            'attachment' => $this->whenLoaded('attachment', fn (): ?array => $this->attachment ? [
                'id' => $this->attachment->id,
                'filename' => $this->attachment->filename,
                'original_name' => $this->attachment->original_name,
                'mime_type' => $this->attachment->mime_type,
                'visibility' => $this->attachment->visibility->value,
                'download_url' => '/api/v1/files/'.$this->attachment->id,
            ] : null),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', fn (): ?array => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
