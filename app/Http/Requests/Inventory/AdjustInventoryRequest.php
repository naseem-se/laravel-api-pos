<?php

namespace App\Http\Requests\Inventory;

use App\Services\InventoryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustInventoryRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'direction' => ['required', 'in:add,remove,waste'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'unit' => ['nullable', 'string', 'max:30'],
            'reason' => ['required_if:direction,waste', 'nullable', Rule::in(InventoryService::WASTE_REASONS)],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            // Waste is explained by its reason, except "other".
            'notes' => [Rule::requiredIf(fn () => $this->input('direction') !== 'waste' || $this->input('reason') === 'other'), 'nullable', 'string', 'max:1000'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function attributes(): array
    {
        return ['unit_cost' => 'cost per unit', 'branch_id' => 'location', 'notes' => 'note', 'expires_on' => 'use-by date'];
    }
}