<?php

namespace App\Http\Requests\Purchasing;

class UpdatePurchaseRequest extends StorePurchaseRequest
{
    public function rules(): array
    {
        return [
            'supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'supplier_invoice_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'purchase_date' => ['sometimes', 'required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:+31 days'],
            'tax_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            'discount_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required_with:items', 'integer', 'distinct', 'exists:inventory_items,id'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0', 'max:99999999'],
            'items.*.unit_cost' => ['required_with:items', 'numeric', 'min:0', 'max:99999999'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}