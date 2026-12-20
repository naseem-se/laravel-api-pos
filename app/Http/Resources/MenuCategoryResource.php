<?php

namespace App\Http\Resources;

use App\Support\ServingTimes;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MenuCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'display_order' => $this->display_order,
            'is_active' => $this->is_active,
            'station_id' => $this->station_id,
            'serve_days' => $this->serve_days,
            'serve_from' => $this->serve_from,
            'serve_to' => $this->serve_to,
            'serving_text' => ServingTimes::of($this->resource)?->text(),
        ];
    }
}