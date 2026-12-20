<?php

namespace App\Http\Requests\Purchasing;

use App\Support\BusinessTime;

class ExpenseScheduleRequest extends StoreExpenseRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['reference'], $rules['expense_date']);

        return [
            ...$rules,
            'frequency' => ['required', 'in:weekly,monthly,yearly'],
            // Dates that have passed are entered at once, so a typing mistake must not add years of rent.
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.BusinessTime::now()->subYear()->toDateString()],
        ];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'starts_on' => 'date'];
    }
}
