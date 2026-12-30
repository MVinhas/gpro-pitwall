<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Service\WearAdvisorService;

/**
 * The card's lines once the weekend is solved. Each one reads the option in force, so the parts, the smoke, the
 * upgrades, the test and the Clear Track Risk always describe the same weekend.
 *
 * @phpstan-import-type Scenario from WeekendSolver
 * @phpstan-import-type Step from PartSchedule
 * @phpstan-import-type Plan from SeasonPlan
 * @phpstan-import-type Line from RaceEngineer
 * @phpstan-type OptionRow array{label: string, changes: string, ctr: int, cost: string, strength: string, end: string,
 *   against: string, short: bool, advised: bool, chosen: bool}
 */
final class PlanLines
{
    private const string BUDGET = '/season#season-budget';
    private const string WEAR = '/cockpit#cockpit-wear';
    private const string TESTING = '/cockpit#cockpit-testing';
    private const array SWAPS = ['free_downgrade', 'downgrade', 'sidegrade'];
    private const array KINDS = [
        'free_downgrade' => 'free downgrade',
        'downgrade' => 'downgrade',
        'sidegrade' => 'same level',
        'upgrade' => 'upgrade',
    ];

    /**
     * @param Plan $plan
     * @return Line
     */
    public static function cash(WeekendAdvice $weekend, array $plan): array
    {
        $partial = $plan['partial'] === [] ? '' : '; ' . implode(', ', $plan['partial']);
        if ($plan['mode'] === 'short') {
            return RaceEngineer::line(
                'cash',
                'Over budget',
                'Misses the target by ' . Money::short($plan['shortfall'] ?? 0) . ' on this plan' . $partial,
                self::BUDGET,
                tone: 'red',
            );
        }

        $start = $plan['season_start'];
        $kept = match ($plan['target_kind']) {
            'reserve' => 'Keeps at least ' . Money::short($plan['target']) . ', half of what you started with',
            'reserve_out_of_reach' => 'Keeps one race of costs in hand (half your start is out of reach)',
            default => match (true) {
                $weekend->problem->promoting() => 'Keeps one race of costs in hand',
                self::weaker($weekend->plan()) => 'The car ends about '
                    . number_format(-$weekend->plan()['held'], 1) . ' PHA a race weaker: '
                    . 'holding it costs over twice what the places pay',
                default => 'Same car strength for the least money',
            },
        };
        $tax = $plan['tax'] > 0
            ? '; ' . Money::short($plan['tax']) . ' of tax on what is above '
                . Money::short(WeekendSolver::TAX_FREE) . ' already taken off'
            : '';

        return RaceEngineer::line(
            'cash',
            'Season ends on about ' . Money::short($plan['end']),
            $kept . $tax . $partial,
            self::BUDGET,
            $start === null ? null : self::signed($plan['end'] - $start) . ' on your start',
        );
    }

    /**
     * What comes off the car and goes on it, upgrades aside. Null when a smoking part is all there is to say.
     *
     * @return ?Line
     */
    public static function parts(WeekendAdvice $weekend): ?array
    {
        $smoking = $weekend->moves(['smoke']);
        if ($weekend->problem->locked) {
            return self::lockedParts($weekend, $smoking);
        }

        $swaps = $weekend->moves(self::SWAPS);
        if ($swaps === []) {
            return $smoking !== [] || $weekend->moves(['upgrade']) !== [] ? null : RaceEngineer::line(
                'parts',
                'Nothing to swap',
                'Every part finishes below 100 %' . self::tested($weekend->plan(), ', the test counted'),
                self::WEAR,
            );
        }

        $names = [];
        $breaks = false;
        foreach ($swaps as $part => $step) {
            $names[] = $part . ' → L' . $step['level'] . ' (' . (self::KINDS[$step['kind']] ?? $step['kind']) . ')';
            $breaks = $breaks || (self::kept($weekend, $part)?->likelyBreak() ?? false);
        }
        $cost = array_sum(array_column($swaps, 'cost'));
        $worn = array_keys(array_filter($swaps, static fn (array $step): bool => $step['beyond']));

        return RaceEngineer::line(
            'parts',
            'Swap ' . implode(', ', $names),
            self::whySwap($weekend, array_keys($swaps))
                . ($worn === [] ? '' : '; a new ' . implode(' and ', $worn) . ' reaches it too'),
            self::WEAR,
            $cost > 0 ? Money::short($cost) : 'free',
            $breaks ? 'red' : 'amber',
        );
    }

    /**
     * @return ?Line
     */
    public static function smoke(WeekendAdvice $weekend, int $season): ?array
    {
        $smoking = $weekend->moves(['smoke']);
        if ($weekend->problem->locked) {
            return null;
        }
        if ($smoking === []) {
            return self::noSmoke($weekend, $season);
        }

        $lines = [];
        foreach (array_keys($smoking) as $part) {
            $risk = self::kept($weekend, $part);
            if ($risk !== null) {
                $chance = (int) round($risk->breakChance * 100);
                $lines[] = $part . ' reaches 100 % on lap ' . $risk->lap . ' of ' . $risk->laps . ', '
                    . ($chance > 0 ? $chance . ' % chance it breaks' : 'too late to break');
            }
        }
        $saves = 0;
        foreach ($weekend->options as $option) {
            if (!$option['smokes'] && $option['test'] === $weekend->plan()['test']) {
                $saves = (int) round($weekend->plan()['score'] - $option['score']);
            }
        }
        $asked = $weekend->problem->smoking;
        $call = match (true) {
            $asked !== 'do' => '',
            -$saves > WeekendSolver::TIE => 'Your call; about ' . $weekend->figure(-$saves)
                . ' worse over the season than swapping; ',
            default => 'Your call; ',
        };

        return RaceEngineer::line(
            'smoke',
            'Let the ' . self::names(array_keys($smoking)) . ' smoke this race',
            $call . implode('; ', $lines) . self::tested($weekend->plan(), '; the test is counted'),
            self::WEAR,
            $saves > WeekendSolver::TIE
                ? 'about ' . $weekend->figure($saves) . ' better than swapping'
                : null,
            'amber',
            choice: self::choice($weekend, 'smoke', $asked, $season) + ['offer' => 'skip'],
        );
    }

    /**
     * @return ?Line
     */
    public static function upgrades(WeekendAdvice $weekend): ?array
    {
        if ($weekend->problem->locked) {
            return null;
        }
        $upgrades = $weekend->moves(['upgrade']);
        $promoting = $weekend->problem->promoting();
        if ($upgrades === []) {
            $later = array_any(
                $weekend->plan()['steps'],
                static fn (array $steps): bool => in_array('upgrade', array_column($steps, 'kind'), true),
            );

            return $promoting ? RaceEngineer::line(
                'upgrades',
                'No upgrade this race',
                $later ? 'The money gains more places later in the season' : 'None gains enough places for its price',
                self::BUDGET,
            ) : null;
        }

        $names = [];
        foreach ($upgrades as $part => $step) {
            $names[] = $part . ' to L' . $step['level'];
        }
        $races = count($weekend->problem->races);

        return RaceEngineer::line(
            'upgrades',
            'Upgrade ' . self::names($names),
            $promoting
                ? 'Most places the season can pay for over the ' . self::races($races) . ' left'
                : (self::weaker($weekend->plan())
                    ? 'The upgrades that still pay for themselves'
                    : 'Cheapest way to keep the car as strong to the end of the season'),
            self::BUDGET,
            Money::short(array_sum(array_column($upgrades, 'cost'))),
        );
    }

    /**
     * A session GPRO would run: whether it pays, when to run it, and what the manager's own call costs.
     *
     * @return Line
     */
    public static function testing(WeekendAdvice $weekend, ?string $track, string $tunes, int $season): array
    {
        $plan = $weekend->plan();
        $asked = $weekend->problem->testing;
        $choice = self::choice($weekend, 'testing', $asked, $season);
        $fee = $weekend->problem->session['cost'] ?? WeekendSolver::SESSION_COST;
        $figure = $fee > 0 ? Money::short($fee) : 'free';
        $with = $weekend->best(true);
        $without = $weekend->best(false);
        $at = $track === null ? '' : ' at ' . $track;

        if ($with === null) {
            $over = self::overLimit($weekend);

            return RaceEngineer::line(
                'testing',
                $over === '' ? 'No test planned' : 'Testing blocked',
                match (true) {
                    $over !== '' => $over . '; GPRO allows no testing above 90 %',
                    $weekend->problem->session === null => 'Its wear on this car is not known',
                    default => 'Even the shortest one would wear a part out',
                },
                self::TESTING,
                // Nothing to choose, but a choice made can still be taken back.
                choice: $asked === null ? null : $choice,
            );
        }
        $better = $without === null ? 0 : (int) round($with['score'] - $without['score']);

        if ($plan['test'] === 'none') {
            return RaceEngineer::line(
                'testing',
                'Skip testing' . $at,
                $asked === 'skip'
                    ? 'Your call' . ($better > WeekendSolver::TIE
                        ? '; testing would be worth about ' . $weekend->figure($better) . ' over the season' : '')
                    : self::whySkip($weekend, $with, -$better),
                self::TESTING,
                $figure,
                choice: $choice,
            );
        }

        $when = match (true) {
            $weekend->problem->locked => 'Test' . $at,
            $plan['test'] === 'first' => 'Test' . $at . ', then update the car',
            default => 'Update the car, then test' . $at,
        };
        $why = [];
        if ($asked === 'do') {
            $why[] = 'Your call' . (-$better > WeekendSolver::TIE
                ? '; about ' . $weekend->figure(-$better) . ' worse over the season than skipping it' : '');
        }
        $why[] = $plan['laps'] . ' laps, ' . $tunes;
        if ($plan['test'] === 'first' && !$weekend->problem->locked) {
            $why[] = 'the wear goes on the parts you have now, not on new ones';
        }
        if ($plan['test'] === 'after' && self::overLimit($weekend) !== '') {
            $why[] = self::overLimit($weekend) . ', and GPRO allows no testing above 90 %';
        }
        $session = $weekend->problem->session;
        if ($session !== null && $plan['laps'] < $session['laps']) {
            $why[] = 'more laps would wear a part out first';
        }

        return RaceEngineer::line(
            'testing',
            $when,
            ucfirst(implode('; ', $why)),
            self::TESTING,
            $figure,
            $plan['headroom'] < 0 ? 'amber' : 'ink',
            choice: $choice,
        );
    }

    /**
     * @param array{cap: int, estimate: bool, start: ?int} $energy
     * @return Line
     */
    public static function ctr(WeekendAdvice $weekend, array $energy, int $current): array
    {
        $plan = $weekend->plan();
        $ctr = $plan['ctr'];
        $next = $plan['ctr_next'];
        $stuck = $weekend->problem->locked ? array_keys($weekend->moves(['smoke'])) : [];
        $places = $ctr * $weekend->problem->placesPerCtr($weekend->problem->races[0]);
        $gains = $places > 0 ? 'About +' . number_format($places, 1) . ' places; ' : '';

        $reason = match (true) {
            $stuck !== [] && $ctr === 0 => self::names($stuck) . (count($stuck) === 1 ? ' reaches' : ' reach')
                . ' 100 % and the car is already updated: CTR 0 keeps the wear lowest',
            $ctr === $energy['cap'] => $gains . lcfirst(RaceEngineer::energyCtrReason(
                $energy['cap'],
                $energy['estimate'],
                $energy['start'],
                $weekend->problem->division,
            )),
            $next === null || $next['gain'] <= 0 => $gains === ''
                ? 'No pace figures for this track: the lowest wear wins'
                : $gains . 'more would only add wear',
            $next['cost'] - $next['gain'] > 0 => $gains . 'CTR ' . $next['ctr'] . ' would gain about '
                . Money::short($next['gain']) . ' more and cost ' . Money::short($next['cost']) . ' in parts',
            default => $gains . 'CTR ' . $next['ctr'] . ' would net under '
                . Money::short(WeekendSolver::TIE) . ' more',
        };

        return RaceEngineer::line(
            'ctr',
            'CTR ' . $ctr,
            ucfirst($reason),
            self::WEAR,
            'On ' . $current . ' now',
            action: $ctr === $current
                ? null
                : ['label' => 'Use ' . $ctr, 'href' => '/engineer?cockpit_risk=' . $ctr],
        );
    }

    /**
     * A driver or staff course, on the terms the plan was made on.
     *
     * @param 'training'|'staff_training' $key
     * @return Line
     */
    public static function course(WeekendAdvice $weekend, Course $course, string $key, int $season): array
    {
        $item = $key === 'training' ? 'training' : 'staff';
        $who = $key === 'training' ? 'driver' : 'staff';
        $over = $course->races === 1 ? 'one race' : $course->races . ' races';
        $worth = 'worth about ' . Money::short($course->worth) . ' in places over ' . $over;
        $reason = match (true) {
            $course->choice === 'do' => 'Your call; ' . $worth,
            $course->choice === 'skip' => 'Your call; ' . $worth,
            $course->pays() && !$course->affordable => ucfirst($worth) . ', but the season cannot pay for it',
            $course->pays() => ucfirst($worth),
            default => 'Only ' . $worth,
        };

        return RaceEngineer::line(
            $key,
            $course->goes() ? 'Train ' . $who . ': ' . $course->name : 'Skip ' . $who . ' training',
            $course->goes() ? $reason : $course->name . ': ' . lcfirst($reason),
            $key === 'training' ? '/cockpit#cockpit-training' : null,
            Money::short($course->cost),
            choice: self::choice($weekend, $item, $course->choice, $season),
        );
    }

    /**
     * Every option side by side, for the manager to weigh against the one in force.
     *
     * @return list<OptionRow>
     */
    public static function options(WeekendAdvice $weekend): array
    {
        $best = $weekend->options[$weekend->advised]['score'];
        $rows = [];
        foreach ($weekend->options as $i => $option) {
            $changes = [];
            foreach ($option['steps'] as $part => $steps) {
                if ($steps[0]['kind'] === 'smoke') {
                    $changes[] = $part . ' smokes';
                } elseif ($steps[0]['kind'] !== 'keep') {
                    $changes[] = $part . ' → L' . $steps[0]['level'];
                }
            }
            $rows[] = [
                'label' => match (true) {
                    $option['test'] === 'none' => 'No test',
                    $weekend->problem->locked => 'Test',
                    $option['test'] === 'first' => 'Test, then update',
                    default => 'Update, then test',
                } . ($option['smokes'] && !$weekend->problem->locked ? ', let parts smoke' : ''),
                'changes' => $changes === [] ? 'None' : implode(', ', $changes),
                'ctr' => $option['ctr'],
                'cost' => $option['spend'] > 0 ? Money::short($option['spend']) : 'Nothing',
                'strength' => sprintf('%+.1f', round(
                    $weekend->problem->promoting() ? $option['strength'] : $option['held'],
                    1,
                ) ?: 0.0),
                'end' => Money::short($option['end']),
                'against' => self::against($weekend, (int) round($option['score'] - $best), $i === $weekend->advised),
                'short' => $option['headroom'] < 0,
                'advised' => $i === $weekend->advised,
                'chosen' => $i === $weekend->chosen,
            ];
        }

        return $rows;
    }

    /**
     * Whether a Stay plan lets strength go, past what a few part levels round to.
     *
     * @param Scenario $plan
     */
    private static function weaker(array $plan): bool
    {
        return $plan['held'] <= -1.0;
    }

    private static function against(WeekendAdvice $weekend, int $difference, bool $advised): string
    {
        return match (true) {
            $advised => '—',
            abs($difference) < WeekendSolver::TIE => 'About even',
            default => ($difference < 0 ? '' : '+') . $weekend->figure($difference),
        };
    }

    /**
     * @param array<string, Step> $smoking
     * @return Line
     */
    private static function lockedParts(WeekendAdvice $weekend, array $smoking): array
    {
        $described = [];
        $breaks = false;
        foreach (array_keys($smoking) as $part) {
            $risk = self::kept($weekend, $part);
            $described[] = $risk?->describe($part) ?? $part . ' reaches 100 % this race';
            $breaks = $breaks || ($risk?->likelyBreak() ?? false);
        }

        return RaceEngineer::line(
            'parts',
            'Car updated',
            $described === []
                ? 'One update per race; the plan reads the car as it is now'
                : implode('; ', $described) . '; no more changes until the next race',
            self::WEAR,
            tone: match (true) {
                $breaks => 'red',
                $described !== [] => 'amber',
                default => 'ink',
            },
        );
    }

    /**
     * Nothing smokes in the plan in force: what it would take, for the manager to choose.
     *
     * @return ?Line null when there is nothing to choose
     */
    private static function noSmoke(WeekendAdvice $weekend, int $season): ?array
    {
        $asked = $weekend->problem->smoking;
        $other = $weekend->smoking();
        if ($other === null) {
            return $asked === null ? null : RaceEngineer::line(
                'smoke',
                $asked === 'do' ? 'No part to let smoke' : "Don't let any part smoke",
                $asked === 'do'
                    ? 'Your call, but none reaches 100 % this race without a likely break'
                    : 'Your call; nothing in this plan would',
                self::WEAR,
                choice: self::choice($weekend, 'smoke', $asked, $season) + ['offer' => 'do'],
            );
        }
        $parts = array_keys(array_filter(
            $other['steps'],
            static fn (array $steps): bool => $steps[0]['kind'] === 'smoke',
        ));
        $better = (int) round($other['score'] - $weekend->plan()['score']);
        $price = match (true) {
            abs($better) < WeekendSolver::TIE => 'work out about even over the season; swapping is the safer way',
            $better < 0 => 'be about ' . $weekend->figure(-$better) . ' worse over the season',
            default => 'be about ' . $weekend->figure($better) . ' better over the season',
        };

        return RaceEngineer::line(
            'smoke',
            "Don't let the " . self::names($parts) . ' smoke',
            $asked === 'skip' ? 'Your call; it would ' . $price : 'It would ' . $price,
            self::WEAR,
            choice: self::choice($weekend, 'smoke', $asked, $season) + ['offer' => 'do'],
        );
    }

    /**
     * @param list<string> $parts
     */
    private static function whySwap(WeekendAdvice $weekend, array $parts): string
    {
        $laps = [];
        $of = 0;
        $blocking = [];
        foreach ($parts as $part) {
            $risk = self::kept($weekend, $part);
            if ($risk === null) {
                $blocking[] = $part;
            } else {
                $laps[] = $part . ' on lap ' . $risk->lap;
                $of = $risk->laps;
            }
        }
        $why = [];
        if ($laps !== []) {
            $why[] = 'If kept, ' . (count($laps) === 1 ? 'it' : 'they') . ' would reach 100 % in the race: '
                . implode(', ', $laps) . ' of ' . $of . self::tested($weekend->plan(), ', the test counted');
        }
        if ($blocking !== []) {
            $why[] = self::names($blocking) . ($weekend->plan()['test'] === 'after'
                ? ' would stop the test: GPRO allows none above 90 %'
                : (count($blocking) === 1 ? ' reaches' : ' reach') . ' 100 % this race');
        }

        return ucfirst(implode('; ', $why));
    }

    /** When a part would reach 100 % this race if it stayed on the car, the weekend's test counted. */
    private static function kept(WeekendAdvice $weekend, string $part): ?SmokeRisk
    {
        $problem = $weekend->problem;
        $plan = $weekend->plan();
        $test = $plan['test'] === 'none' ? 0.0 : ($problem->session['rates'][$part] ?? 0.0) * $plan['laps'];

        return SmokeRisk::for(
            (float) $problem->parts[$part]['start'] + round($test, 1),
            $plan['race_wear'][$part],
            $problem->races[0]['laps'],
        );
    }

    /**
     * @param Scenario $with
     */
    private static function whySkip(WeekendAdvice $weekend, array $with, int $worse): string
    {
        $gain = $with['tested'];
        $adds = $gain >= 0.05
            ? 'It would add ' . number_format($gain, 1) . ' PHA a race from three races on'
            : 'Nothing it adds would reach the car this season';

        return $adds . ($worse > WeekendSolver::TIE
            ? ', and leave you about ' . $weekend->figure($worse) . ' worse off with its cost and wear'
            : ', no more than it costs');
    }

    private static function overLimit(WeekendAdvice $weekend): string
    {
        $over = [];
        foreach ($weekend->problem->parts as $part => $row) {
            $percent = WearAdvisorService::percent((float) $row['start']);
            if ($percent > 90) {
                $over[] = $part . ' at ' . $percent . ' %';
            }
        }

        return implode(', ', $over);
    }

    /** @param Scenario $plan */
    private static function tested(array $plan, string $words): string
    {
        return $plan['test'] === 'none' ? '' : $words;
    }

    /** @return array{item: string, chosen: ?string, season: int, race: int} */
    private static function choice(WeekendAdvice $weekend, string $item, ?string $chosen, int $season): array
    {
        return [
            'item' => $item,
            'chosen' => $chosen,
            'season' => $season,
            'race' => $weekend->problem->races[0]['race'],
        ];
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
    }

    private static function races(int $count): string
    {
        return $count === 1 ? '1 race' : $count . ' races';
    }

    private static function signed(int $amount): string
    {
        return ($amount < 0 ? '' : '+') . Money::short($amount);
    }
}
