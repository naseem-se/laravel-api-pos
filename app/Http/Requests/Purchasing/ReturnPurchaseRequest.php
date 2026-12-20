<?php

namespace App\Http\Requests\Purchasing;

// The same form as a delivery, but the goods have to be named and the reason given.
class ReturnPurchaseRequest extends ReceivePurchaseRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'items' => ['required', 'array', 'min:1'],
            'notes' => ['required', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'notes' => 'reason'];
    }
}
