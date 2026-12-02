<?php

namespace App\Http\Resources\Api\V1\Expense;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class ExpenseCategoryResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
        ];
    }
}
