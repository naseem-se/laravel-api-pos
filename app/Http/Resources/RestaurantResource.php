<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RestaurantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'logo_url' => $this->logo_url,
            'address' => $this->address,
            'contact_phone' => $this->contact_phone,
            'contact_email' => $this->contact_email,
            'settings' => ['cashierDiscountLimitPercent' => Restaurant::DEFAULT_CASHIER_DISCOUNT_LIMIT, ...($this->settings ?? [])],
            'created_at' => $this->created_at
        ];
    }
}