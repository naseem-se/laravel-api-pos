<?php

namespace App\Http\Requests\Purchasing;

use App\Support\BusinessTime;
use Illuminate\Foundation\Http\FormRequest;

class ReceivePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Left out: everything still to come.
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.purchase_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
            'happened_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.BusinessTime::now()->toDateString()],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function attributes(): array
    {
        return ['happened_on' => 'date', 'items.*.quantity' => 'amount', 'items.*.expires_on' => 'use-by date'];
    }
}
