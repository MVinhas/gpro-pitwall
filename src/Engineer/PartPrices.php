<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * What GPRO charges for a new part. Every manager pays the same: 3,770 stored cars held one price per part and
 * level, and each level costs 1.2385 times the one below. GPRO lists only the levels it offers now, and none once
 * the car is updated, so the season is priced from here.
 */
final class PartPrices
{
    public const int MAX_LEVEL = 9;
    private const float STEP = 1.2385;
    private const array LEVEL_ONE = [
        'Chassis' => 1_292_539,
        'Engine' => 3_311_737,
        'Front Wing' => 1_551_354,
        'Rear Wing' => 1_504_126,
        'Underbody' => 510_128,
        'Sidepods' => 459_831,
        'Cooling' => 454_545,
        'Gearbox' => 3_098_104,
        'Brakes' => 697_674,
        'Suspension' => 1_181_545,
        'Electronics' => 938_416,
    ];

    /**
     * Price by level. When $listed carries GPRO's own price for a level and it is not the known one, the whole
     * scale follows it.
     *
     * @param array<int, int> $listed prices GPRO offers now, by level
     * @return array<int, int>
     */
    public static function for(string $part, array $listed = []): array
    {
        $one = (float) (self::LEVEL_ONE[$part] ?? 0);
        foreach ($listed as $level => $price) {
            $known = $one * self::STEP ** ($level - 1);
            if ($price > 0 && abs($known - $price) > 1.0) {
                $one = $price / self::STEP ** ($level - 1);
                break;
            }
        }
        $prices = [];
        for ($level = 1; $level <= self::MAX_LEVEL; $level++) {
            $prices[$level] = (int) round($one * self::STEP ** ($level - 1));
        }

        return $listed + $prices;
    }
}
