<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $money = fn ($value) => $value === null ? null : (float) $value;

        return [
            'id' => $this->id,
            'user' => ['id' => $this->user->id, 'name' => $this->user->name],
            'opened_at' => $this->opened_at,
            'opening_cash' => (float) $this->opening_cash,
            'closed_at' => $this->closed_at,
            'closed_by' => $this->closedBy?->name,
            'expected_cash' => $this->closed_at ? $money($this->expected_cash) : $this->cashInDrawer(),
            'counted_cash' => $money($this->counted_cash),
            'difference' => $money($this->difference),
            'notes' => $this->notes,

            $this->mergeWhen($this->resource->relationLoaded('payments'), function () {
                $sum = fn ($rows) => round((float) $rows->sum('amount'), 2);
                $cash = $this->payments->where('method', 'cash');

                return [
                    'cash_payments' => $sum($cash->where('amount', '>', 0)),
                    'cash_refunds' => $sum($cash->where('amount', '<', 0)),
                    'cash_in' => $sum($this->movements->where('amount', '>', 0)),
                    'cash_out' => $sum($this->movements->where('amount', '<', 0)),
                    'card' => $sum($this->payments->where('method', 'card')),
                    'online' => $sum($this->payments->where('method', 'online')),
                    'movements' => $this->movements->map(fn ($movement) => [
                        'id' => $movement->id,
                        'type' => $movement->type,
                        'amount' => (float) $movement->amount,
                        'reason' => $movement->reason,
                        'user' => $movement->user?->name,
                        'created_at' => $movement->created_at,
                    ]),
                ];
            }),
        ];
    }
}
