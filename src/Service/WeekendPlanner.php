<?php

declare(strict_types=1);

namespace App\Service;

use App\Cache\CacheInterface;
use App\Engineer\WeekendAdvice;
use App\Engineer\WeekendProblem;
use App\Engineer\WeekendSolver;

/**
 * Solves a weekend once: planning every option takes about a second, and the Engineer, the Cockpit's swap card and
 * each move of a slider ask about the same one.
 *
 * @phpstan-import-type Solved from WeekendSolver
 * @phpstan-import-type Scenario from WeekendSolver
 */
class WeekendPlanner
{
    /** Bump when the solver or the shape of its answer changes: var/cache outlives a deploy. */
    private const string KEY = 'engineer.weekend.v1.';
    private const int TTL = 86_400;
    /** Seconds one page view spends solving before the weekends still to solve get only the shortest look. */
    private const float PAGE = 6.0;
    private const float SHORTEST = 0.5;

    private float $spent = 0.0;

    /**
     * @param array<string, array{power: int|float, handling: int|float, acceleration: int|float}> $contribution
     *        PHA points one level of each part adds
     */
    public function __construct(
        private readonly CarWearService $wear,
        private readonly CacheInterface $cache,
        private readonly array $contribution,
    ) {
    }

    public function advise(WeekendProblem $problem): WeekendAdvice
    {
        $key = self::KEY . hash('sha256', serialize([$problem, $this->contribution]));
        $result = $this->cache->get($key);
        if (!is_array($result)) {
            $since = hrtime(true);
            $result = (new WeekendSolver($problem, $this->wear, $this->contribution))
                ->solve(max(self::SHORTEST, min(WeekendSolver::PATIENCE, self::PAGE - $this->spent)));
            $this->spent += (hrtime(true) - $since) / 1e9;
            $this->cache->set($key, $result, self::TTL);
        }

        /** @var Solved $result */
        return new WeekendAdvice(
            $problem,
            $result['options'],
            $result['advised'],
            $result['chosen'],
            $result['target'],
            $result['target_kind'],
        );
    }

    /**
     * The solver again, on the terms of one of the weekend's plans, for a question the plan itself does not answer.
     *
     * @param ?Scenario $plan the one in force when left out
     */
    public function reopen(WeekendAdvice $advice, ?array $plan = null): WeekendSolver
    {
        $solver = new WeekendSolver($advice->problem, $this->wear, $this->contribution);
        $solver->resume($plan ?? $advice->plan());

        return $solver;
    }
}
