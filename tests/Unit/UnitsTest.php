<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Models\InventoryItem;
use App\Support\Units;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UnitsTest extends TestCase
{
    private function item(array $values): InventoryItem
    {
        return (new InventoryItem)->forceFill(['name' => 'Rice', ...$values]);
    }

    #[Test]
    public function amounts_convert_to_the_stock_unit(): void
    {
        $rice = $this->item(['unit' => 'kg', 'purchase_unit' => 'sack', 'units_per_purchase_unit' => 25]);

        $this->assertSame(['kg', 'sack', 'g'], array_column(Units::for($rice), 'unit'));
        $this->assertEqualsWithDelta(50.0, Units::toStock($rice, 2, 'sack'), 0.00001);
        $this->assertEqualsWithDelta(0.25, Units::toStock($rice, 250, 'g'), 0.00001);
        $this->assertEqualsWithDelta(3.0, Units::toStock($rice, 3, null), 0.00001);
    }

    #[Test]
    public function an_unknown_unit_is_refused(): void
    {
        $this->expectException(ApiException::class);
        Units::toStock($this->item(['unit' => 'pc']), 1, 'kg');
    }

    #[Test]
    public function an_amount_that_rounds_to_nothing_is_refused(): void
    {
        $this->expectException(ApiException::class);
        Units::toStock($this->item(['unit' => 'kg']), 0.01, 'g'); // 0.00001 kg is below 4 decimals
    }
}
