<?php

namespace App\Http\Requests\Order;

use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
{
    public const ADDRESS_RULES = ['nullable', 'string', 'max:500'];

    public const FEE_RULES = ['nullable', 'numeric', 'min:0', 'max:99999', 'decimal:0,2'];

    public function authorize(): bool { return true; }

    public function messages(): array
    {
        return [
            'customer_phone.regex' => Customer::PHONE_MESSAGE,
            'delivery_address.required_if' => 'Enter the address for the delivery.',
        ];
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'held_order_id' => ['nullable', 'integer'],
            'order_type' => ['required', 'in:dine-in,takeaway,delivery'],
            'table_id' => ['required_if:order_type,dine-in', 'nullable', 'integer', 'exists:tables,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', ...Customer::PHONE_RULES],
            'delivery_address' => ['required_if:order_type,delivery', ...self::ADDRESS_RULES],
            'delivery_fee' => self::FEE_RULES,
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.selected_modifiers' => ['nullable', 'array'],
            'items.*.selected_modifiers.*.group_id' => ['required_with:items.*.selected_modifiers', 'integer'],
            'items.*.selected_modifiers.*.option_id' => ['required_with:items.*.selected_modifiers', 'integer'],
            'items.*.selected_modifiers.*.combo_item_id' => ['nullable', 'integer'], // which dish of a combo it is for
        ];
    }
}