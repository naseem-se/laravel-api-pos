<?php

namespace App\Http\Requests\Order;

use Illuminate\Support\Arr;

class HoldOrderRequest extends StoreOrderRequest
{
    public function rules(): array
    {
        return [
            ...Arr::except(parent::rules(), ['order_type', 'held_order_id']),
            'idempotency_key' => ['required', 'string', 'max:64'],
            'table_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
        ];
    }
}
