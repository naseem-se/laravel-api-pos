<?php

namespace App\Support;

use App\Exceptions\ApiException;
use App\Models\InventoryItem;

// Stock is kept in one unit per item. Amounts may be typed in any unit listed here.
class Units
{
    private const METRIC = [
        ['g' => 1, 'kg' => 1000],
        ['ml' => 1, 'l' => 1000],
    ];

    /** @return array<int, array{unit: string, factor: float}> factor: how many stock units one of these is */
    public static function for(InventoryItem $item): array
    {
        $units = [['unit' => $item->unit, 'factor' => 1.0]];

        if ($item->purchase_unit && (float) $item->units_per_purchase_unit > 0) {
            $units[] = ['unit' => $item->purchase_unit, 'factor' => (float) $item->units_per_purchase_unit];
        }

        foreach (self::METRIC as $family) {
            foreach (isset($family[$item->unit]) ? $family : [] as $unit => $size) {
                if (! in_array($unit, array_column($units, 'unit'), true)) {
                    $units[] = ['unit' => $unit, 'factor' => $size / $family[$item->unit]];
                }
            }
        }

        return $units;
    }

    public static function factor(InventoryItem $item, ?string $unit): float
    {
        foreach (self::for($item) as $known) {
            if ($unit === null || $known['unit'] === $unit) {
                return $known['factor'];
            }
        }

        throw ApiException::badRequest("'{$item->name}' cannot be measured in '{$unit}'.");
    }

    public static function toStock(InventoryItem $item, float $quantity, ?string $unit): float
    {
        $converted = round($quantity * self::factor($item, $unit), 4);
        if ($converted == 0 && $quantity != 0) {
            throw ApiException::badRequest("That amount of '{$item->name}' is too small to record in {$item->unit}.");
        }

        return $converted;
    }
}
