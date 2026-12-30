<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * A driver or staff course on offer this weekend: what it returns in places, against what it costs.
 */
final readonly class Course
{
    private function __construct(
        public string $name,
        public int $cost,
        public float $places,
        public int $worth,
        public int $races,
        public ?string $choice,
        public bool $affordable = true,
    ) {
    }

    /**
     * The driver course that returns the most over its cost while the contract runs.
     *
     * @param list<array{name: string, cost: int, gains: array<string, float>, ...}> $courses
     */
    public static function driver(
        array $courses,
        string $division,
        int $races,
        float $perPlace,
        ?string $choice,
    ): ?self {
        $best = null;
        foreach ($courses as $course) {
            $places = Worth::driverPha($course['gains']) * Worth::placesPerPha($division) * $races;
            $worth = (int) round($places * $perPlace);
            if ($best === null || $worth - $course['cost'] > $best->worth - $best->cost) {
                $best = new self($course['name'], $course['cost'], $places, $worth, $races, $choice);
            }
        }

        return $best;
    }

    /**
     * Staff stay on, so their course is counted over a whole season. Pit stops are the one thing it was seen to
     * move, and Efficiency moves them most.
     *
     * @param list<array<string, mixed>> $courses GPRO's availTrainings rows
     */
    public static function staff(array $courses, float $perPlace, ?string $choice): ?self
    {
        $offered = array_values(array_filter($courses, static fn (array $c): bool => is_string($c['name'] ?? null)
            && is_numeric($c['cost'] ?? null) && (int) $c['cost'] > 0));
        $pick = $offered[0] ?? null;
        foreach ($offered as $course) {
            if (($course['value'] ?? null) === 'efficiency') {
                $pick = $course;
            }
        }
        if ($pick === null) {
            return null;
        }
        $places = Worth::STAFF_COURSE_PLACES * SeasonObjective::RACES;

        return new self(
            (string) $pick['name'],
            (int) $pick['cost'],
            $places,
            (int) round($places * $perPlace),
            SeasonObjective::RACES,
            $choice,
        );
    }

    public function pays(): bool
    {
        return $this->worth > $this->cost;
    }

    /** Whether the weekend is planned with it: the manager's call first, then whether it pays and fits. */
    public function goes(): bool
    {
        return match ($this->choice) {
            'do' => true,
            'skip' => false,
            default => $this->pays() && $this->affordable,
        };
    }

    public function unaffordable(): self
    {
        return clone($this, ['affordable' => false]);
    }
}
