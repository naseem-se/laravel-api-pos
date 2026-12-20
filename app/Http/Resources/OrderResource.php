<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'order_type' => $this->order_type,
            'status' => $this->status,
            'is_priority' => (bool) $this->is_priority,
            'subtotal_amount' => (float) $this->subtotal_amount,
            'tax_rate_percent' => $this->tax_rate_percent === null ? null : (float) $this->tax_rate_percent,
            'tax_amount' => (float) $this->tax_amount,
            'discount_amount' => (float) $this->discount_amount,
            'discount_reason' => $this->discount_reason,
            'delivery_fee' => (float) $this->delivery_fee,
            'total_amount' => (float) $this->total_amount,
            'notes' => $this->notes,
            'customer_name' => $this->customer_name,
            'customer' => $this->whenLoaded('customer', fn () => $request->user()->can('take_orders') ? $this->customer?->only(['id', 'name', 'phone', 'notes']) : null),
            'delivery_address' => $request->user()->can('take_orders') ? $this->delivery_address : null,
            'rider_name' => $this->rider_name,
            'created_at' => $this->created_at,
            'closed_at' => $this->closed_at,

            $this->mergeWhen($this->resource->relationLoaded('payments'), fn () => [
                'payment_status' => $this->paymentStatus(),
                'payment_methods' => $this->paymentMethods(),
                'paid_amount' => $this->paidAmount(),
                'balance_due' => $this->balanceDue(),
                'payments' => $this->payments->map(fn ($payment) => [
                    'id' => $payment->id,
                    'method' => $payment->method,
                    'amount' => (float) $payment->amount,
                    'tendered' => $payment->tendered === null ? null : (float) $payment->tendered,
                    'reason' => $payment->reason,
                    'created_at' => $payment->created_at,
                ]),
            ]),

            'table' => $this->whenLoaded('table', fn () => $this->table ? [
                'id' => $this->table->id, 'table_number' => $this->table->table_number,
            ] : null),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => $this->branch->id, 'name' => $this->branch->name,
            ] : null),
            'split_from' => $this->whenLoaded('splitFrom', fn () => $this->splitFrom?->only(['id', 'order_number'])),
            'merged_into' => $this->whenLoaded('mergedInto', fn () => $this->mergedInto?->only(['id', 'order_number'])),
            'placed_by' => $this->whenLoaded('placedBy', fn () => $this->placedBy ? [
                'id' => $this->placedBy->id, 'name' => $this->placedBy->name,
            ] : null),

            'items' => $this->whenLoaded('items', function () {
                return $this->items->map(function ($item) {
                    $modifiers = $item->relationLoaded('modifiers') && $item->modifiers
                        ? $item->modifiers->map(fn ($m) => [
                            'group_id' => $m->group_id,
                            'option_id' => $m->option_id,
                            'group_name' => $m->group_name,
                            'option_name' => $m->option_name,
                            'price_delta' => (float) $m->price_delta,
                            'pricing_mode' => $m->pricing_mode,
                        ])->all()
                        : [];
                    
                    return [
                        'id' => $item->id,
                        'menu_item_id' => $item->menu_item_id,
                        'name' => $item->name,
                        'price' => (float) $item->price,
                        'quantity' => $item->quantity,
                        'subtotal' => (float) $item->subtotal,
                        'notes' => $item->notes,
                        'station_id' => $item->station_id,
                        'status' => $item->kitchenStatus(),
                        'ready_at' => $item->ready_at,
                        'selected_modifiers' => $modifiers,
                        'combo_item_id' => $item->combo_item_id,
                        'combo' => $item->relationLoaded('combo') ? $item->combo?->only(['id', 'menu_item_id', 'name', 'quantity']) : null,
                    ];
                });
            }),

            'status_history' => $this->whenLoaded('statusHistory', fn () => $this->statusHistory->map(fn ($h) => [
                'status' => $h->status,
                'changed_at' => $h->changed_at,
            ])),
        ];
    }
}