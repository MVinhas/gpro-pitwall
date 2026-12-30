<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Cache\Adapter\NullCache;
use App\Engineer\WeekendAdvice;
use App\Engineer\WeekendProblem;
use App\Service\CarWearService;
use App\Service\WeekendPlanner;

/** Solves as usual and keeps every weekend it was asked about. */
final class RecordingWeekendPlanner extends WeekendPlanner
{
    /** @var list<WeekendProblem> */
    public array $asked = [];

    /**
     * @param array<string, array{power: int|float, handling: int|float, acceleration: int|float}> $contribution
     */
    public function __construct(CarWearService $wear, array $contribution, private readonly bool $fails = false)
    {
        parent::__construct($wear, new NullCache(), $contribution);
    }

    public function advise(WeekendProblem $problem): WeekendAdvice
    {
        $this->asked[] = $problem;
        if ($this->fails) {
            throw new \RuntimeException('no plan');
        }

        return parent::advise($problem);
    }
}
