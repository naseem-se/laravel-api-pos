<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMenuRecipeRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'items' => ['present', 'array'],
            'items.*.inventory_item_id' => ['required', 'integer', 'distinct', 'exists:inventory_items,id'],
            'items.*.quantity_per_item' => ['required', 'numeric', 'gt:0'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            // What an option adds to the recipe; below zero when it uses less.
            'options' => ['sometimes', 'array'],
            'options.*.option_id' => ['required', 'integer', 'distinct'],
            'options.*.items' => ['present', 'array'],
            'options.*.items.*.inventory_item_id' => ['required', 'integer'],
            'options.*.items.*.quantity_per_item' => ['required', 'numeric', 'not_in:0'],
            'options.*.items.*.unit' => ['nullable', 'string', 'max:30'],
        ];
    }
}