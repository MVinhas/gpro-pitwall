<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * A solved weekend: every option planned to the end of the season, the one the engineer would take and the one the
 * manager's own calls leave in force. Every line of the card reads from here, so none can assume another weekend.
 *
 * @phpstan-import-type Scenario from WeekendSolver
 * @phpstan-import-type Step from PartSchedule
 */
final readonly class WeekendAdvice
{
    /**
     * @param non-empty-list<Scenario> $options
     * @param 'cushion'|'reserve'|'reserve_out_of_reach' $targetKind
     */
    public function __construct(
        public WeekendProblem $problem,
        public array $options,
        public int $advised,
        public int $chosen,
        public int $target,
        public string $targetKind,
    ) {
    }

    /** @return Scenario the option in force: the engineer's, unless the manager decided otherwise */
    public function plan(): array
    {
        return $this->options[$this->chosen];
    }

    /** @return Scenario|null the best option that does, or does not, run a testing session */
    public function best(bool $testing): ?array
    {
        $best = $this->options[WeekendSolver::best(
            $this->options,
            $testing ? 'do' : 'skip',
            $this->problem->smoking,
        )];

        return ($best['test'] !== 'none') === $testing ? $best : null;
    }

    /** @return Scenario|null the same session as the one in force, letting a part smoke */
    public function smoking(): ?array
    {
        $plan = $this->plan();
        foreach ($this->options as $option) {
            if ($option['smokes'] && $option['test'] === $plan['test']) {
                return $option;
            }
        }

        return null;
    }

    /**
     * What the plan in force does this weekend, by part.
     *
     * @param list<string> $kinds
     * @return array<string, Step>
     */
    public function moves(array $kinds): array
    {
        $moves = [];
        foreach ($this->plan()['steps'] as $part => $steps) {
            if (in_array($steps[0]['kind'], $kinds, true)) {
                $moves[$part] = $steps[0];
            }
        }

        return $moves;
    }

    /** The gap between two scores in what the objective counts: money, or places under Promote. */
    public function figure(int $difference): string
    {
        if (!$this->problem->promoting()) {
            return Money::short($difference);
        }
        $places = $difference / WeekendSolver::DEAREST_PROMOTE
            / (PrizeTable::perPlace($this->problem->division) ?: PrizeTable::perPlace('Rookie'));

        return number_format($places, 1) . ' places';
    }
}
