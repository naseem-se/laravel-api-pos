<?php

namespace App\Http\Requests\Menu;

use App\Support\ServingTimes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;

class StoreMenuItemRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    protected function prepareForValidation(): void
    {
        if ($this->has('category_id') && ! $this->has('menu_category_id')) {
            $this->merge(['menu_category_id' => $this->input('category_id')]);
        }

        if ($this->has('preparation_time_minutes') && ! $this->filled('preparation_time_minutes')) {
            $this->merge(['preparation_time_minutes' => null]);
        }
        if ($this->has('image_url') && ! $this->filled('image_url')) {
            $this->merge(['image_url' => null]);
        }
    }

    public function rules(): array
    {
        return [
            'menu_category_id' => ['required', 'integer', 'exists:menu_categories,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0', 'max:999999', 'decimal:0,2'],
            'image_url' => ['nullable', 'string', 'max:255', 'regex:#^(https?://|/)#i'],
            'station_id' => ['nullable', 'integer', 'exists:stations,id'],
            'preparation_time_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            ...ServingTimes::rules(),

            // Two dishes of one kind can be two rows, so each gets its own choices.
            'combo_items' => ['nullable', 'array', 'max:20'],
            'combo_items.*.id' => ['nullable', 'integer'],
            'combo_items.*.menu_item_id' => ['required', 'integer'],
            'combo_items.*.quantity' => ['required', 'integer', 'between:1,99'],

            'modifier_groups' => ['nullable', 'array'],
            'modifier_groups.*.id' => ['nullable', 'integer'],
            'modifier_groups.*.name' => ['required_with:modifier_groups', 'string', 'max:255'],
            'modifier_groups.*.selection_type' => ['required_with:modifier_groups', 'in:single,multiple'],
            'modifier_groups.*.pricing_mode' => ['required_with:modifier_groups', 'in:additive,override'],
            'modifier_groups.*.is_required' => ['nullable', 'boolean'],
            'modifier_groups.*.options' => ['required_with:modifier_groups', 'array', 'min:1'],
            'modifier_groups.*.options.*.id' => ['nullable', 'integer'],
            'modifier_groups.*.options.*.name' => ['required', 'string', 'max:255'],
            'modifier_groups.*.options.*.price_delta' => ['required', 'numeric', 'between:-999999,999999', 'decimal:0,2'],

        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            foreach ($this->input('modifier_groups', []) as $index => $group) {
                foreach ($group['options'] ?? [] as $o => $option) {
                    $delta = $option['price_delta'] ?? 0;
                    if (! is_numeric($delta)) {
                        continue;
                    }
                    if (($group['pricing_mode'] ?? null) === 'override' && $delta < 0) {
                        $validator->errors()->add("modifier_groups.{$index}.options.{$o}.price_delta", "'{$option['name']}': the price cannot be below 0.");
                    } elseif (is_numeric($this->input('price')) && $this->input('price') + $delta < 0) {
                        $validator->errors()->add("modifier_groups.{$index}.options.{$o}.price_delta", "'{$option['name']}' cannot take off more than the dish costs.");
                    }
                }
                if (($group['pricing_mode'] ?? null) === 'override' && ($group['selection_type'] ?? null) === 'multiple') {
                    $validator->errors()->add(
                        "modifier_groups.{$index}",
                        "'{$group['name']}': this price option allows customers to choose only one item"
                    );
                }
            }
        });
    }
}