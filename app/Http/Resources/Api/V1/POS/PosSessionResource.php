<?php

namespace App\Http\Resources\Api\V1\POS;

use App\Http\Resources\Api\V1\BaseApiResource;
use Illuminate\Http\Request;

class PosSessionResource extends BaseApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'cashier' => $this->whenLoaded('cashier', fn (): array => [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ]),
            'opening_cash' => $this->opening_cash,
            'opened_at' => $this->opened_at?->toISOString(),
            'closed_at' => $this->closed_at?->toISOString(),
            'closing_summary' => $this->when($this->status === 'closed', [
                'opening_cash' => $this->opening_cash,
                'cash_sales' => $this->cash_sales,
                'other_payments' => $this->other_payments,
                'cash_in' => $this->cash_in,
                'cash_out' => $this->cash_out,
                'refunds' => $this->refunds,
                'expected_cash' => $this->expected_cash,
                'actual_cash' => $this->actual_cash,
                'difference' => $this->difference,
            ]),
        ];
    }
}
