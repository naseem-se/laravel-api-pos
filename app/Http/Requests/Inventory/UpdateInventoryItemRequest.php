<?php

namespace App\Http\Requests\Inventory;

class UpdateInventoryItemRequest extends StoreInventoryItemRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:100'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'unit' => ['sometimes', 'required', 'string', 'max:30'],
            'purchase_unit' => ['sometimes', 'nullable', 'string', 'max:30', 'required_with:units_per_purchase_unit', 'different:unit'],
            'units_per_purchase_unit' => ['sometimes', 'nullable', 'numeric', 'min:0.0001', 'max:999999', 'required_with:purchase_unit'],
            'low_stock_threshold' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999'],
            'cost_per_unit' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999'],
            'cost_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}