<?php

namespace App\Http\Requests\Order;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PayOrderRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:64'],
            'method' => ['required', Rule::in(Payment::METHODS)],
            // Left out, it means everything still due.
            'amount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'tendered' => ['nullable', 'numeric', 'gt:0', 'max:99999999', 'decimal:0,2'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'discount_reason' => [Rule::requiredIf(fn () => (float) $this->input('discount_amount') > 0), 'nullable', 'string', 'max:255'],
        ];
    }
}
