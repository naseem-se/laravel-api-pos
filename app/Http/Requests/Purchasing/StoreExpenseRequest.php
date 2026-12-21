<?php

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;

class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'category' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:255'],
            'vendor' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999', 'decimal:0,2'],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'reference' => ['nullable', 'string', 'max:150'],
            'expense_date' => ['required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:+31 days'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function attributes(): array
    {
        return ['branch_id' => 'location', 'payment_method' => 'payment method', 'expense_date' => 'expense date'];
    }

    public function messages(): array
    {
        return [
            'expense_date.after_or_equal' => 'The date must be in 2000 or later.',
            'expense_date.before_or_equal' => 'The date cannot be more than a month ahead.',
        ];
    }
}
