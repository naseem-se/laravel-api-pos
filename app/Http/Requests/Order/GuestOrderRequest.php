<?php

namespace App\Http\Requests\Order;

// As for staff, with tighter limits: anyone with the code can send this.
class GuestOrderRequest extends StoreOrderRequest
{
    public function rules(): array
    {
        return [
            ...array_intersect_key(parent::rules(), array_flip([
                'items.*.menu_item_id', 'items.*.selected_modifiers.*.group_id',
                'items.*.selected_modifiers.*.option_id', 'items.*.selected_modifiers.*.combo_item_id',
            ])),
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64'],
            'customer_name' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:300'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.selected_modifiers' => ['nullable', 'array', 'max:30'],
        ];
    }
}
