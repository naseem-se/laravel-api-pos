<?php

namespace App\Http\Requests\Purchasing;

class UpdateExpenseRequest extends StoreExpenseRequest
{
    public function rules(): array
    {
        return [
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'category' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['sometimes', 'required', 'string', 'max:255'],
            'vendor' => ['sometimes', 'nullable', 'string', 'max:255'],
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:99999999', 'decimal:0,2'],
            'payment_method' => ['sometimes', 'required', 'in:cash,bank_transfer,card,other'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:150'],
            'expense_date' => ['sometimes', 'required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:+31 days'],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}