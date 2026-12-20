<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'table_number' => $this->table_number,
            'capacity' => $this->capacity,
            'status' => $this->status,
            'reserved_for' => $this->reserved_for,
            'area' => $this->area,
            'pos_x' => $this->pos_x,
            'pos_y' => $this->pos_y,
            'qr_token' => $this->when($request->user()?->can('manage_tables') ?? false, $this->qr_token),
            'joined_to' => $this->whenLoaded('joinedTo', fn () => $this->joinedTo ? [
                'id' => $this->joinedTo->id,
                'table_number' => $this->joinedTo->table_number,
            ] : null),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null),
            
        ];
    }
}