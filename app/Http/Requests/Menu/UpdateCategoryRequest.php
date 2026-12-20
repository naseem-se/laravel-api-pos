<?php

namespace App\Http\Requests\Menu;

use App\Support\ServingTimes;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'station_id' => ['nullable', 'integer', 'exists:stations,id'],
            ...ServingTimes::rules(),
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}