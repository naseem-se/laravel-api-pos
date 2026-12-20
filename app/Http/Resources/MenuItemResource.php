<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MenuItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $imageUrl = $this->image_url;
        if ($imageUrl) {
            $imagePath = parse_url($imageUrl, PHP_URL_PATH) ?: $imageUrl;
            $imageHost = parse_url($imageUrl, PHP_URL_HOST);
            $isCurrentHost = ! $imageHost || $imageHost === $request->getHost();
            $isLocalHost = in_array($imageHost, ['localhost', '127.0.0.1'], true);

            if (str_starts_with($imagePath, '/storage/') && ($isCurrentHost || $isLocalHost)) {
                $imageUrl = $request->getSchemeAndHttpHost().$imagePath;
            } elseif (! $imageHost && ! parse_url($imageUrl, PHP_URL_SCHEME)) {
                $imagePath = preg_replace('#^/?storage/#', '', $imagePath);
                $imageUrl = $request->getSchemeAndHttpHost().'/storage/'.ltrim($imagePath, '/');
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'price' => (float) $this->price,
            'image_url' => $imageUrl,
            'is_available' => $this->is_available,
            'preparation_time_minutes' => $this->preparation_time_minutes,
            'station_id' => $this->station_id,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'name' => $this->category->name,
            ]),
            'serve_days' => $this->serve_days,
            'serve_from' => $this->serve_from,
            'serve_to' => $this->serve_to,
            'modifier_groups' => $this->presentGroups($this->resource),
            $this->mergeWhen($this->resource->relationLoaded('comboItems') && $this->resource->relationLoaded('category'), fn () => [
                'serving_text' => $this->servingTimes()?->text(),
                'is_served_now' => $this->isServedNow(),
                'is_orderable' => $this->isInStock() && $this->isServedNow(),
                'combo_items' => $this->comboItems->map(fn ($part) => [
                    'id' => $part->id,
                    'menu_item_id' => $part->menu_item_id,
                    'name' => $part->menuItem->name,
                    'quantity' => $part->quantity,
                    'is_available' => $part->menuItem->is_available,
                    'price' => (float) $part->menuItem->price,
                    'starting_price' => $part->menuItem->startingPrice(),
                    'modifier_groups' => $this->presentGroups($part->menuItem),
                ]),
            ]),
        ];
    }

    private function presentGroups($item)
    {
        return $item->modifierGroups->map(fn ($group) => [
            'id' => $group->id,
            'name' => $group->name,
            'selection_type' => $group->selection_type,
            'pricing_mode' => $group->pricing_mode,
            'is_required' => $group->is_required,
            'options' => $group->options->map(fn ($opt) => [
                'id' => $opt->id,
                'name' => $opt->name,
                'price_delta' => (float) $opt->price_delta,
            ]),
        ]);
    }
}