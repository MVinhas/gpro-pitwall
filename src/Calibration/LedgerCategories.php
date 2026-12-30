<?php

declare(strict_types=1);

namespace App\Calibration;

final readonly class LedgerCategories
{
    public const array ORDER = [
        'Sponsors', 'Prize money', 'Salaries', 'Facilities', 'Tyres', 'Track time', 'Training', 'Other',
    ];

    private const array PATTERNS = [
        'Sponsors' => '/^Sponsor/i',
        // The race analysis words the same payments its own way ("Driver race position", "Driver salary").
        'Prize money' => '/^(Race \d+ finish position|(Driver )?Qualifying position|Driver race position'
            . '|Early qualifying bonus)/i',
        'Salaries' => '/^(Salar|(Driver|Staff|Technical director) salary)/i',
        'Facilities' => '/^Facilit/i',
        'Tyres' => '/^Tyre/i',
        'Track time' => '/^(Practice lap|Qualify \d+ lap|Testing session)/i',
        'Training' => '/^(Driver|Staff) training/i',
    ];

    public static function categorise(string $description): string
    {
        foreach (self::PATTERNS as $category => $pattern) {
            if (preg_match($pattern, trim($description)) === 1) {
                return $category;
            }
        }

        return 'Other';
    }
}
