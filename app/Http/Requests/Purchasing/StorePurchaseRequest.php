<?php

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;

class StorePurchaseRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:100'],
            'purchase_date' => ['required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:+31 days'],
            'tax_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'integer', 'distinct', 'exists:inventory_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return [
            'supplier_id' => 'supplier',
            'branch_id' => 'location',
            'supplier_invoice_number' => 'invoice number',
            'purchase_date' => 'purchase date',
            'items.*.inventory_item_id' => 'stock item',
            'items.*.unit_cost' => 'unit cost',
        ];
    }

    public function messages(): array
    {
        return [
            'purchase_date.after_or_equal' => 'The date must be in 2000 or later.',
            'purchase_date.before_or_equal' => 'The date cannot be more than a month ahead.',
        ];
    }
}
