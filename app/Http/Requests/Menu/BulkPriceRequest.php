<?php

namespace App\Http\Requests\Menu;

use Illuminate\Foundation\Http\FormRequest;

class BulkPriceRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'item_ids' => ['required', 'array', 'max:1000'],
            'item_ids.*' => ['integer', 'distinct'],
            'type' => ['required', 'in:percent,amount'],
            'value' => ['required', 'numeric', 'decimal:0,2', 'not_in:0', 'between:-100000,100000'],
            'round_to' => ['nullable', 'integer', 'in:1,5,10,50,100'],
            // From the preview. Without it nothing is saved.
            'confirmation' => ['nullable', 'string', 'max:64'],
        ];
    }
}
