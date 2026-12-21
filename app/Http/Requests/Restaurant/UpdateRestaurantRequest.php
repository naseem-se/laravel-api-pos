<?php

namespace App\Http\Requests\Restaurant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRestaurantRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'logo_url' => ['nullable', 'string', 'max:255', 'regex:#^(https?://|/)#i'],

            'tax_rate_percent' => ['sometimes', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'tax_after_discount' => ['sometimes', 'boolean'],
            'tables_need_cleaning' => ['sometimes', 'boolean'],
            'guest_ordering' => ['sometimes', 'boolean'],
            'cashier_discount_limit_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            // Amounts are stored with two decimals, so currencies with three are refused.
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/', 'not_in:BHD,IQD,JOD,KWD,LYD,OMR,TND'],
            'receipt_paper_width' => ['sometimes', 'in:58mm,80mm'],
        ];
    }
}