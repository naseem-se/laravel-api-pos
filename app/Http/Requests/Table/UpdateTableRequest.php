<?php

namespace App\Http\Requests\Table;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTableRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    protected function prepareForValidation(): void
    {
        if ($this->has('branch_id') && ! $this->filled('branch_id')) {
            $this->merge(['branch_id' => null]);
        }
    }

    public function rules(): array
    {
        return [
            'table_number' => ['sometimes', 'required', 'string', 'max:50'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:500'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'area' => ['nullable', 'string', 'max:60'],
            'pos_x' => ['nullable', 'required_with:pos_y', 'integer', 'between:0,11'],
            'pos_y' => ['nullable', 'required_with:pos_x', 'integer', 'between:0,7'],
        ];
    }
}