<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\PartPrices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartPrices::class)]
final class PartPricesTest extends TestCase
{
    /** Prices GPRO showed on real cars. */
    public function testItMatchesWhatGproCharges(): void
    {
        $engine = PartPrices::for('Engine');
        $brakes = PartPrices::for('Brakes');

        self::assertSame([3_311_737, 7_791_837, 18_332_594], [$engine[1], $engine[5], $engine[9]]);
        self::assertSame([697_674, 1_641_484, 3_862_074], [$brakes[1], $brakes[5], $brakes[9]]);
    }

    public function testAPriceGproListsWinsAndMovesTheScale(): void
    {
        $prices = PartPrices::for('Brakes', [3 => 2_140_300]);

        self::assertSame(2_140_300, $prices[3]);
        self::assertEqualsWithDelta(2_140_300 * 1.2385, $prices[4], 1);
        self::assertEqualsWithDelta(2_140_300 / 1.2385, $prices[2], 1);
    }

    public function testAMatchingListedPriceChangesNothing(): void
    {
        self::assertEquals(PartPrices::for('Brakes'), PartPrices::for('Brakes', [2 => 864_069]));
    }
}
