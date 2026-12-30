<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Service\WearAdvisorService;
use App\Support\Ordinal;

/**
 * @phpstan-import-type SmokeQuote from EngineerInputs
 * @phpstan-import-type BoostAdvice from EngineerInputs
 * @phpstan-import-type TyreAdvice from TyreSupplierAdvisor
 * @phpstan-import-type DriverAdvice from DriverHiringAdvisor
 * @phpstan-type Line array{
 *     key: string,
 *     answer: string,
 *     figure: ?string,
 *     reason: string,
 *     anchor: ?string,
 *     tone: string,
 *     action: ?array{label: string, href: string},
 *     step: 'season'|'car'|'prep'|'race',
 *     choice?: Choice
 * }
 * @phpstan-type Choice array{item: string, chosen: ?string, season: int, race: int, offer?: 'do'|'skip'}
 */
final class RaceEngineer
{
    private const string SMOKE_COST = 'expect smoke and lost time, and a retirement if it comes early';
    private const string SMOKE_BREAK = 'halves the race money and upsets sponsors';

    /** What each admitted risk-curve group means for this race, as the reason names it. */
    private const array RISK_FACTORS = [
        'weather' => 'a wet race',
        'hard_track' => 'a track that is hard to pass on',
        'low_grip' => 'low grip',
        'midfield' => 'a midfield start',
        'aggressiveness' => "the driver's aggressiveness",
        'experience' => "the driver's experience",
        'concentration' => "the driver's concentration",
    ];

    private const array BOOST_ORDINALS = [1 => 'Even one stint', 2 => 'A second stint', 3 => 'A third stint'];
    private const string NOTHING = 'Nothing to do';
    private const string STALE = 'After you save the race setup';
    private const string NOT_RANKED = 'No division baseline: drivers not ranked';
    private const string SKIP_CALL = 'Your call; the money stays in the budget';

    /** Which step of the weekend each line belongs to; brief() keeps lines of one step together. */
    public const array STEPS = [
        'objective' => 'season',
        'tyres' => 'season',
        'driver' => 'season',
        'cash' => 'season',
        'staff' => 'season',
        'stale' => 'season',
        'parts' => 'car',
        'smoke' => 'car',
        'upgrades' => 'car',
        'training' => 'prep',
        'staff_training' => 'prep',
        'testing' => 'prep',
        'ctr' => 'race',
        'risk' => 'race',
        'boost' => 'race',
    ];

    /**
     * @return list<Line>
     */
    public static function brief(EngineerInputs $in): array
    {
        $lines = [self::objective($in)];
        if ($in->objective['over']) {
            return $lines;
        }

        $tyres = self::tyres($in);
        if ($tyres !== null) {
            $lines[] = $tyres;
        }
        if ($in->driverAdvice !== null) {
            $lines[] = self::driverLine($in->driverAdvice);
        }

        $weekend = $in->weekend;
        $car = $weekend === null ? [self::parts($in), self::smoke($in)] : [
            PlanLines::parts($weekend),
            PlanLines::smoke($weekend, $in->season),
            PlanLines::upgrades($weekend),
        ];
        $prep = [self::testing($in), self::training($in), self::staffTraining($in)];
        // The steps follow the order the weekend is driven in: a test on the old parts comes before the update.
        $testFirst = $weekend !== null && $weekend->plan()['test'] === 'first';
        $optional = [
            $weekend === null || $in->plan === null ? self::cash($in) : PlanLines::cash($weekend, $in->plan),
            self::staff($in),
            ...($testFirst ? [...$prep, ...$car] : [...$car, ...$prep]),
            $weekend === null ? self::ctr($in) : PlanLines::ctr($weekend, [
                'cap' => $weekend->problem->energyCap,
                'estimate' => $in->energyEstimate,
                'start' => $in->energyStart,
            ], $in->currentCtr),
            self::risk($in),
            self::boost($in),
        ];

        return [...$lines, ...array_values(array_filter($optional))];
    }

    /**
     * The whole brief once a race has finished since the last sync: nothing else is safe to say.
     *
     * @return Line
     */
    public static function stale(): array
    {
        return self::line('stale', 'New race weekend', "Re-sync for this weekend's advice", tone: 'amber');
    }

    /**
     * @return ?Line
     */
    private static function tyres(EngineerInputs $in): ?array
    {
        $advice = $in->tyreAdvice;
        if ($advice === null) {
            return null;
        }

        $reason = match ($advice['reason']) {
            'best' => 'Best balance for your calendar',
            'band' => 'Within 10% of ' . $advice['best'] . ', and '
                . Money::short((array_column($advice['rows'], 'cost', 'name')[$advice['best']] ?? $advice['cost'])
                    - $advice['cost']) . ' a race cheaper',
            'budget_short' => 'Budget short: cheapest supplier your division allows',
        };
        if ($advice['wet_edge'] && $advice['reason'] !== 'budget_short' && $in->division !== null) {
            $reason .= "; your driver's talent (" . $advice['talent'] . ') is at or above the '
                . $in->division . ' average (' . $advice['baseline'] . '), so rain counts more';
        }
        if (!$advice['finances_known']) {
            $reason .= '; finances unknown, picked on performance';
        }

        return self::line(
            'tyres',
            'Sign ' . $advice['pick'],
            $reason,
            anchor: '/engineer#engineer-tyres',
            figure: Money::short($advice['cost']) . ' a race',
        );
    }

    /**
     * @param DriverAdvice $advice
     * @return Line
     */
    public static function driverLine(array $advice): array
    {
        $verdict = $advice['verdict'];
        $needsShortlist = $verdict === 'replace' || $verdict === 'hire';
        $name = $advice['current']['name'] ?? '';
        $left = $advice['current']['races_left'] ?? 0;
        $pick = $advice['shortlist'][0] ?? null;
        $figure = null;
        $suffixed = true;

        if ($needsShortlist && !$advice['market_known']) {
            $answer = 'Driver market unavailable';
            $reason = 'Open Recruitment to retry';
            $tone = 'amber';
        } elseif ($needsShortlist && !$advice['ranked']) {
            $answer = $verdict === 'hire' ? 'Sign a driver' : 'Replace ' . $name;
            $reason = self::NOT_RANKED;
            $tone = $verdict === 'hire' ? 'red' : 'amber';
            $suffixed = false;
        } elseif ($needsShortlist && $pick === null) {
            $answer = 'No driver passes your rules';
            $reason = match ($advice['top_out']) {
                'retiring' => 'Most are retiring',
                'cap' => "Most are over your division's cap",
                'age' => 'Most are 35 or older',
                'offers' => 'Most already have offers',
                'salary_average' => "Most cost more than your group's average",
                'salary_plan' => "Most salaries don't fit the plan",
                'switch_cost' => 'Most cost too much to sign',
                default => 'The market has nobody for your division',
            };
            $tone = $verdict === 'hire' ? 'red' : 'amber';
        } elseif ($verdict === 'keep') {
            $answer = 'Keep ' . $name;
            $figure = self::races($left) . ' left';
            [$reason, $tone] = match ($advice['reason']) {
                'over_cap' => [
                    'Over the ' . ($advice['cap'] ?? 0) . ' cap: cannot be extended, contract ends in '
                        . self::races($left),
                    'amber',
                ],
                'no_extension' => ['GPRO offers no extension now', 'ink'],
                'retiring_later' => ['Retires at the end of the season', 'amber'],
                default => [match (true) {
                    !$advice['market_known'] => 'Driver market unavailable: nobody was compared',
                    !$advice['ranked'] => self::NOT_RANKED,
                    default => 'No clearly better driver you can afford',
                }, 'ink'],
            };
            $suffixed = $advice['reason'] !== 'none';
        } elseif ($verdict === 'extend') {
            $answer = 'Extend ' . $name . ' by ' . DriverHiringAdvisor::CONTRACT_RACES . ' races';
            $extension = $advice['extension'];
            if ($extension !== null) {
                $figure = ($extension['exact'] ? '' : 'about ') . Money::short($extension['fee']) . ' + '
                    . Money::short($extension['salary']) . ' a race';
            }
            if ($advice['reason'] === 'extension_budget_short') {
                $reason = 'Budget short: no race without a driver';
                $tone = 'red';
            } elseif ($advice['urgent']) {
                $reason = 'Last chance: ' . ($left > 0 ? self::races($left) . ' left' : 'his contract has run out');
                $tone = 'red';
            } else {
                $reason = self::races($left) . ' left on his contract';
                $tone = 'amber';
            }
        } else {
            $answer = ($verdict === 'hire' ? 'Sign ' : 'Replace ' . $name . ' with ') . ($pick['name'] ?? '');
            $figure = Money::short($pick['salary'] ?? 0) . ' a race';
            $reason = match ($advice['reason']) {
                'leaving_cap' => 'Over the ' . ($advice['cap'] ?? 0) . ' cap: he leaves in ' . self::races($left),
                'leaving_retiring' => 'He retires at the end of the season',
                'better' => 'Scores ' . number_format($pick['gain'] ?? 0.0, 1) . ' points higher than ' . $name,
                'extension_over_budget' => 'His extension does not fit the plan',
                default => 'No driver under contract',
            };
            $tone = 'amber';
        }

        if ($suffixed && $advice['market_known'] && !$advice['ranked']) {
            $reason .= '; no division baseline, drivers not ranked';
        }
        if ($suffixed && $verdict !== 'keep' && !$advice['finances_known']) {
            $reason .= '; finances unknown';
        }

        return self::line(
            'driver',
            $answer,
            $reason,
            anchor: '/engineer#engineer-driver',
            figure: $figure,
            tone: $tone,
        );
    }

    private static function races(int $count): string
    {
        return $count === 1 ? '1 race' : $count . ' races';
    }

    /**
     * @return Line
     */
    private static function objective(EngineerInputs $in): array
    {
        $o = $in->objective;
        $pinnedBlind = $o['pinned'] && $o['proposed'] === null;
        $reason = $o['reasons'][0] ?? match (true) {
            $o['over'] => '',
            $o['objective'] === null => "Your position in the group isn't known yet; treated as Stay",
            $pinnedBlind => "Your position in the group isn't known yet",
            default => '',
        };
        $tone = $o['warning'] !== null || $o['cash_alarm'] ? 'amber' : 'ink';

        return self::line('objective', $o['label'], $reason, figure: self::objectiveFigure($o['numbers']), tone: $tone);
    }

    /**
     * @param array<string, int|null> $n
     */
    private static function objectiveFigure(array $n): ?string
    {
        $parts = [];
        if (($n['pos'] ?? null) !== null) {
            $parts[] = 'P' . $n['pos'];
        }
        if (($n['gap'] ?? 0) > 0 && ($n['line_pos'] ?? null) !== null) {
            $parts[] = $n['gap'] . ' pts behind P' . $n['line_pos'];
        }
        if (($n['races_left'] ?? null) !== null) {
            $parts[] = $n['races_left'] . ($n['races_left'] === 1 ? ' race left' : ' races left');
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @return Line
     */
    private static function cash(EngineerInputs $in): array
    {
        $free = self::free($in);
        if ($free === null) {
            return self::line(
                'cash',
                'Costs unknown — sync once after a race',
                'Spending is checked against your balance until costs are known',
            );
        }

        $forced = $in->forcedSwapCost ?? 0;
        $figure = Money::short($free);

        return match (true) {
            $free < 0 => self::line(
                'cash',
                'Cash runs out this season',
                'Committed costs outrun income before the last race',
                figure: $figure,
                tone: 'red',
            ),
            $free < $forced => self::line(
                'cash',
                'Tight — repairs may not fit',
                'Free cash is below the ' . Money::short($forced) . ' of forced swaps',
                figure: $figure,
                tone: 'amber',
            ),
            default => self::line(
                'cash',
                'Cash covers the season',
                'Free cash after committed costs to the last race',
                figure: $figure,
            ),
        };
    }

    /**
     * Without a plan, the highest CTR where no part breaks.
     *
     * @return ?Line
     */
    private static function ctr(EngineerInputs $in): ?array
    {
        if ($in->ctrCeiling === null) {
            return $in->unknownTrack === null ? null : self::line(
                'ctr',
                'No race settings for ' . $in->unknownTrack,
                "CTR, risks and boost need the track's figures",
                tone: 'amber',
            );
        }

        $stuck = self::stuckCtrReason($in);
        $rated = $in->pushAdvice === null ? '' : 'Race rated ' . $in->pushAdvice . ': ';
        $target = min($in->ctrCeiling, $in->energyCap ?? $in->ctrCeiling);
        $reason = match (true) {
            $stuck !== null && $target === 0 => $stuck,
            $target < $in->ctrCeiling => self::energyCtrReason(
                $target,
                $in->energyEstimate,
                $in->energyStart,
                $in->division,
            ),
            default => $rated . 'the highest CTR where no part breaks; season costs unknown',
        };

        return self::line(
            'ctr',
            'CTR ' . $target,
            $reason,
            '/cockpit#cockpit-wear',
            'On ' . $in->currentCtr . ' now',
            action: $target === $in->currentCtr
                ? null
                : ['label' => 'Use ' . $target, 'href' => '/engineer?cockpit_risk=' . $target],
        );
    }

    /**
     * Without the track's wear figures no part's race can be projected, so "nothing to swap" would be a guess:
     * the line says so and names the parts nearest the limit now.
     *
     * @return Line
     */
    private static function unknownTrackParts(EngineerInputs $in, string $track): array
    {
        $wear = $in->carWear;
        arsort($wear);
        $worst = array_map(
            static fn (string $part, float|int $percent): string => $part . ' ' . $percent . ' %',
            array_keys(array_slice($wear, 0, 3, true)),
            array_slice($wear, 0, 3, true),
        );

        return self::line(
            'parts',
            'No wear figures for ' . $track,
            'Check the swaps yourself' . ($worst === [] ? '' : '; most worn: ' . implode(', ', $worst)),
            tone: 'amber',
        );
    }

    /**
     * Why CTR 0 is advised on an updated car: a part reaches 100% at any CTR and can't be swapped any more.
     */
    private static function stuckCtrReason(EngineerInputs $in): ?string
    {
        if (!$in->carUpdated || $in->stuckSmoke === []) {
            return null;
        }

        return self::reaches($in->stuckSmoke) . ' and the car is already updated: CTR 0 keeps '
            . self::possessive($in->stuckSmoke) . ' wear lowest';
    }

    public static function energyCtrReason(int $cap, bool $estimate, ?int $start, ?string $division): string
    {
        if (!$estimate && $start !== null) {
            return 'Capped at ' . $cap . ": your driver's energy (about " . $start
                . '% at the start) would run out above that';
        }

        return 'Capped at ' . $cap . ': a rough ' . ($division === null ? '' : $division . ' ')
            . "estimate of what your driver's energy allows";
    }

    /**
     * @param list<string> $parts
     */
    private static function reaches(array $parts): string
    {
        return implode(', ', $parts) . (count($parts) === 1 ? ' reaches' : ' reach') . ' 100 % this race';
    }

    /**
     * @param list<string> $parts
     */
    private static function possessive(array $parts): string
    {
        return count($parts) === 1 ? 'its' : 'their';
    }

    /**
     * Without a plan: the parts that would reach 100 % this race, less the ones let smoke. Null when every one of
     * them is let smoke: the smoke line stands in for it.
     *
     * @return ?Line
     */
    private static function parts(EngineerInputs $in): ?array
    {
        if ($in->carUpdated) {
            return self::updatedParts($in);
        }
        if ($in->unknownTrack !== null) {
            return self::unknownTrackParts($in, $in->unknownTrack);
        }

        $smoked = self::letSmoke($in);
        $forced = array_values(array_diff(self::forced($in), $smoked));
        if ($forced === [] && $smoked !== []) {
            return null;
        }
        // A part that ends the race below 100 % stays on the car: a swap would only spend money.
        if ($forced === []) {
            return self::line('parts', 'Nothing to swap', 'No forced swap this race', '/cockpit#cockpit-wear');
        }

        $cost = $in->forcedSwapCost === null ? null : $in->forcedSwapCost - self::freedBy($in, $smoked);
        $breaks = false;
        $reasons = [];
        foreach ($forced as $part) {
            $risk = $in->smoke[$part]['risk'] ?? null;
            $name = count($forced) > 1 ? $part : null;
            $breaks = $breaks || ($risk?->likelyBreak() ?? false);
            $reasons[] = $risk?->describe($name)
                ?? ($name === null ? 'Reaches' : $name . ' reaches') . ' 100 % this race';
        }

        return self::line(
            'parts',
            'Swap ' . implode(', ', $forced),
            implode('; ', $reasons),
            '/cockpit#cockpit-wear',
            $cost === null ? null : Money::short($cost),
            $breaks || self::spendable($in) < ($cost ?? 0) ? 'red' : 'amber',
        );
    }

    /**
     * @return Line
     */
    private static function updatedParts(EngineerInputs $in): array
    {
        $stuck = $in->stuckSmoke;
        if ($stuck === []) {
            return self::line(
                'parts',
                'Car updated',
                'One update per race; the plan reads the car as it is now',
                '/cockpit#cockpit-wear',
            );
        }

        $breaks = false;
        $described = [];
        foreach ($stuck as $part) {
            $risk = $in->smoke[$part]['risk'] ?? null;
            if ($risk === null) {
                $described = null;
                break;
            }
            $described[] = $risk->describe($part);
            $breaks = $breaks || $risk->likelyBreak();
        }
        $reason = $described === null ? self::reaches($stuck) . ': ' . self::SMOKE_COST : implode('; ', $described);

        return self::line(
            'parts',
            'Car updated',
            $reason . '; no more changes until the next race',
            '/cockpit#cockpit-wear',
            tone: $described !== null && $breaks ? 'red' : 'amber',
        );
    }

    /**
     * The parts the Cockpit says this race forces out.
     *
     * @return list<string>
     */
    private static function forced(EngineerInputs $in): array
    {
        return array_column($in->wearAdvice['swap'] ?? [], 'part');
    }

    /**
     * Without a plan nothing says what a swap saves over the season, so a part is let smoke only while the forced
     * swaps don't fit the money: the least likely to break first, never one likely to break or unpriced.
     *
     * @return list<string>
     */
    private static function letSmoke(EngineerInputs $in): array
    {
        if ($in->carUpdated) {
            return [];
        }

        $candidates = [];
        foreach (self::forced($in) as $part) {
            $quote = $in->smoke[$part] ?? null;
            // A free swap (a spare, a free downgrade) frees nothing by waiting.
            if ($quote !== null && !$quote['risk']->likelyBreak() && $quote['price'] !== null && $quote['cost'] > 0) {
                $candidates[$part] = $quote;
            }
        }
        uksort($candidates, static fn (string $a, string $b): int => [
            $candidates[$a]['risk']->breakChance, $candidates[$b]['cost'], $a,
        ] <=> [
            $candidates[$b]['risk']->breakChance, $candidates[$a]['cost'], $b,
        ]);
        $shortfall = ($in->forcedSwapCost ?? 0) - self::spendable($in);
        $taken = [];
        foreach ($candidates as $part => $quote) {
            if ($shortfall <= 0) {
                break;
            }
            $taken[$part] = true;
            $shortfall -= (int) $quote['cost'];
        }

        return array_values(array_filter(
            self::forced($in),
            static fn (string $part): bool => isset($taken[$part]),
        ));
    }

    /**
     * @param list<string> $parts
     */
    private static function freedBy(EngineerInputs $in, array $parts): int
    {
        return array_sum(array_map(static fn (string $part): int => $in->smoke[$part]['cost'] ?? 0, $parts));
    }

    /**
     * @return ?Line
     */
    private static function smoke(EngineerInputs $in): ?array
    {
        $parts = self::letSmoke($in);
        if ($parts === []) {
            return null;
        }

        /** @var array<string, SmokeQuote> $quotes */
        $quotes = array_intersect_key($in->smoke, array_flip($parts));
        $figure = 'frees ' . Money::short(self::freedBy($in, $parts)) . ' this race';

        $last = array_pop($parts);
        $names = $parts === [] ? $last : implode(', ', $parts) . ' and ' . $last;
        $parts[] = $last;

        return self::line(
            'smoke',
            'Let the ' . $names . ' smoke this race',
            count($parts) === 1 ? self::smokeReason($quotes[$last], null) : self::smokeReasons($quotes),
            '/cockpit#cockpit-wear',
            $figure,
            'amber',
        );
    }

    /**
     * @param SmokeQuote $quote
     */
    private static function smokeReason(array $quote, ?string $part): string
    {
        $odds = self::breaks($quote) ? self::odds($quote) . ', which ' . self::SMOKE_BREAK : self::odds($quote);

        return self::smokeClause($quote, $part) . '; ' . $odds . '; ' . self::smokeTail($part);
    }

    /**
     * @param array<string, SmokeQuote> $quotes
     */
    private static function smokeReasons(array $quotes): string
    {
        $clauses = [];
        $tails = [];
        $breaks = false;
        foreach ($quotes as $part => $quote) {
            $clauses[] = self::smokeClause($quote, $part) . ', ' . self::odds($quote);
            $tails[] = self::smokeTail($part);
            $breaks = $breaks || self::breaks($quote);
        }
        $break = $breaks ? '; a break ' . self::SMOKE_BREAK : '';

        return implode('; ', $clauses) . $break . '; ' . implode('; ', $tails);
    }

    /**
     * @param SmokeQuote $quote
     */
    private static function smokeClause(array $quote, ?string $part): string
    {
        $risk = $quote['risk'];

        return ($part === null ? 'Reaches' : $part . ' reaches') . ' 100 % on lap ' . $risk->lap . ' of '
            . $risk->laps . ': about ' . $risk->smokeLaps . ($risk->smokeLaps === 1 ? ' lap' : ' laps')
            . ' of smoke (~' . Money::short($quote['price']['time'] ?? 0) . ' in places)';
    }

    /**
     * @param SmokeQuote $quote
     */
    private static function pct(array $quote): int
    {
        return (int) round($quote['risk']->breakChance * 100);
    }

    /**
     * @param SmokeQuote $quote
     */
    private static function breaks(array $quote): bool
    {
        return self::pct($quote) > 0;
    }

    /**
     * @param SmokeQuote $quote
     */
    private static function odds(array $quote): string
    {
        return self::breaks($quote) ? self::pct($quote) . ' % chance it breaks' : 'too short to break';
    }

    private static function smokeTail(?string $part): string
    {
        return 'replace ' . ($part === null ? 'it' : 'the ' . $part) . ' next race';
    }

    /**
     * @return Line
     */
    private static function training(EngineerInputs $in): array
    {
        $anchor = '/cockpit#cockpit-training';
        if ($in->driverTrained) {
            return self::line('training', 'Driver trained this race', 'Nothing more to spend on it this race', $anchor);
        }
        if ($in->weekend !== null && $in->course !== null) {
            return PlanLines::course($in->weekend, $in->course, 'training', $in->season);
        }

        $pick = $in->trainingPick;
        if ($pick === null) {
            return self::line('training', self::NOTHING, 'No course is worth the money right now', $anchor);
        }

        $figure = Money::short($pick['cost']);
        $affords = self::affords($in, $pick['cost']);
        [$train, $reason, $tone] = match ($in->trainingChoice) {
            'do' => $affords
                ? [true, 'Your call', 'ink']
                : [true, "Your call; your balance doesn't cover it", 'amber'],
            'skip' => [false, self::SKIP_CALL, 'ink'],
            default => [$affords, $affords ? self::affordReason($in) : self::skipReason($in), 'ink'],
        };

        return self::line(
            'training',
            $train ? 'Train ' . $pick['name'] : 'Skip ' . $pick['name'] . ' training',
            $reason,
            $anchor,
            $figure,
            $tone,
            choice: self::choice($in, 'training', $in->trainingChoice),
        );
    }

    /**
     * Staff courses are weighed against the season, so they wait for a plan.
     *
     * @return ?Line
     */
    private static function staffTraining(EngineerInputs $in): ?array
    {
        if ($in->staffTrained) {
            return self::line('staff_training', 'Staff trained this race', 'Nothing more to spend on it this race');
        }

        return $in->weekend === null || $in->staffCourse === null
            ? null
            : PlanLines::course($in->weekend, $in->staffCourse, 'staff_training', $in->season);
    }

    /**
     * @return Line
     */
    private static function testing(EngineerInputs $in): array
    {
        $anchor = '/cockpit#cockpit-testing';
        $target = $in->testingTarget;
        $gate = $in->testingGate ?? new TestingGate(TestingGate::CLOSED);
        if ($in->tested && ($in->weekend === null || $in->weekend->plan()['test'] === 'none')) {
            return self::line('testing', 'Testing done this race', 'Nothing more to spend on it this race', $anchor);
        }
        if ($gate->state === TestingGate::CLOSED || $target === null) {
            return self::line('testing', self::NOTHING, 'No testing session is open', $anchor);
        }
        if ($gate->state === TestingGate::ROOKIE) {
            return self::line('testing', 'No testing in Rookie', "Testing doesn't pay in Rookie", $anchor);
        }

        $tunes = 'tunes for ' . ($target['track_name'] ?? 'race ' . $target['race'])
            . ($target['track_name'] === null ? '' : ' (race ' . $target['race'] . ')');
        if ($in->weekend !== null) {
            return PlanLines::testing($in->weekend, $in->testingTrack, $tunes, $in->season);
        }
        if ($gate->state === TestingGate::BLOCKED) {
            return self::line('testing', 'Testing blocked', self::blockedReason($gate), $anchor);
        }

        $at = $in->testingTrack === null ? ' this week' : ' at ' . $in->testingTrack;
        [$answer, $reason, $tone] = match ($in->testingChoice) {
            'do' => self::affords($in, $in->testingCost)
                ? ['Test' . $at, 'Your call; ' . $in->testingLaps . ' laps counted in the wear, ' . $tunes, 'ink']
                : ['Test' . $at, "Your call; your balance doesn't cover it", 'amber'],
            'skip' => ['Skip testing' . $at, self::SKIP_CALL, 'ink'],
            default => ['Skip testing' . $at, "The season can't be planned yet, so its wear can't be weighed", 'ink'],
        };

        return self::line(
            'testing',
            $answer,
            $reason,
            $anchor,
            Money::short($in->testingCost),
            $tone,
            choice: self::choice($in, 'testing', $in->testingChoice),
        );
    }

    private static function blockedReason(TestingGate $gate): string
    {
        $parts = array_map(
            static fn (array $b): string => $b['part'] . ' at ' . $b['wear'] . ' %',
            $gate->blocking,
        );

        return implode(', ', $parts) . '; GPRO allows no testing above 90 %';
    }

    /**
     * @return ?Line
     */
    private static function staff(EngineerInputs $in): ?array
    {
        $staff = $in->staffStanding;
        if ($staff === null || !$staff['nudge']) {
            return null;
        }

        return self::line(
            'staff',
            'Staff and facilities trail your group',
            'Staff OA ' . Ordinal::of($staff['rank']) . ' of ' . $staff['of'] . '; the ' . $staff['band']
                . ' third averages ' . $staff['band_average'] . ', you have ' . $staff['own'],
            tone: 'amber',
        );
    }

    /**
     * @return ?Line
     */
    private static function risk(EngineerInputs $in): ?array
    {
        if ($in->risk === null) {
            return null;
        }

        $strategy = ['label' => 'Settings in Strategy', 'href' => '/strategy'];
        if ($in->weatherStale) {
            return self::line('risk', self::STALE, 'The advice reads the saved setup and weather', action: $strategy);
        }

        $risk = $in->risk;
        $races = $risk['races'] ?? 0;
        $needed = $risk['needed'] ?? 0;
        $usual = $risk['usual'] ?? null;
        if (($risk['source'] ?? 'estimate') === 'learned' && $usual !== null) {
            $places = $risk['places'] ?? 0.0;
            $worth = abs($places) >= 0.05
                ? sprintf('about %+.1f places against the usual %d/%d', $places, $usual[0], $usual[1])
                : sprintf('as good as the usual %d/%d', $usual[0], $usual[1]);
            $factors = array_map(
                static fn (string $factor): string => self::RISK_FACTORS[$factor] ?? $factor,
                $risk['factors'] ?? [],
            );
            $reason = 'Learned from ' . number_format($races) . ' races'
                . ($factors === [] ? '' : ', adjusted for ' . implode(' and ', $factors))
                . ': ' . $worth;
        } elseif ($races < $needed) {
            $reason = 'Estimate while the engineer learns: ' . number_format($races) . ' of '
                . number_format($needed) . ' races';
        } else {
            $reason = 'Estimate: ' . number_format($races) . ' races do not yet show what the risks do';
        }

        return self::line(
            'risk',
            'Overtake ' . $risk['overtake'] . ' · Defend ' . $risk['defend'],
            $reason,
            action: $strategy,
        );
    }

    /**
     * @return ?Line
     */
    private static function boost(EngineerInputs $in): ?array
    {
        $boost = $in->boost;
        if ($boost === null) {
            return null;
        }

        $strategy = ['label' => 'Laps in Strategy', 'href' => '/strategy'];
        if ($in->weatherStale) {
            return self::line('boost', self::STALE, 'The fuel figure reads the saved setup', action: $strategy);
        }

        $stints = $boost['stints'];
        $answer = $stints === 0
            ? 'No boost'
            : 'Boost: ' . $stints . ($stints === 1 ? ' stint' : ' stints') . ' · +' . $boost['litres'] . ' L';

        return self::line('boost', $answer, self::boostReason($boost), action: $strategy);
    }

    /**
     * With every stint taken the reason says what they buy; otherwise why the next one is left out. Only a
     * reason that quotes places or prize money says the track is hard to pass on: those figures carry the cut.
     *
     * @param BoostAdvice $boost
     */
    private static function boostReason(array $boost): string
    {
        if (!$boost['weighed']) {
            return 'Fuel for ' . $boost['stints'] . ' stints; the wear is unknown, so it is not weighed';
        }

        $hard = static fn (string $reason): string => $boost['hard_to_pass']
            ? 'Hard to pass here: ' . lcfirst($reason)
            : $reason;

        $blocked = $boost['blocked'];
        if ($blocked !== null) {
            $stint = self::BOOST_ORDINALS[$blocked['stints']] ?? 'Another stint';
            $cost = Money::short($blocked['cost']);

            return match ($blocked['why']) {
                'part' => $stint . ' takes ' . $blocked['part'] . ' to 100 %',
                'cash' => $stint . ' costs ' . $cost
                    . ' in parts brought forward, more than the season can still pay',
                'value' => $hard(
                    $stint . ' gains about ' . Money::short($blocked['gain']) . ' and costs ' . $cost
                    . ' in parts brought forward',
                ),
            };
        }

        $cost = Money::short($boost['cost']);
        if ($boost['cost'] > 0) {
            return $boost['pace_known']
                ? $hard('About ' . number_format($boost['places'], 1) . ' places for ' . $cost
                    . ' in parts brought forward')
                : 'No pace figure for this track; it brings ' . $cost . ' in parts forward';
        }

        $wear = $boost['most'] ? 'no part reaches the limit' : 'it buys no extra part this season';
        if (!$boost['pace_known']) {
            return 'No pace figure for this track; ' . $wear;
        }

        $places = 'About ' . number_format($boost['places'], 1) . ' places';

        return $hard($places . ($boost['most'] ? '; ' : ', and ') . $wear);
    }

    private static function affords(EngineerInputs $in, int $cost): bool
    {
        $reserve = self::objectiveIs($in, SeasonObjective::STAY) ? $in->forcedSwapCost ?? 0 : 0;

        return self::spendable($in) >= $cost + $reserve;
    }

    private static function skipReason(EngineerInputs $in): string
    {
        $known = $in->outlook['known'];
        if (self::objectiveIs($in, SeasonObjective::STAY)) {
            return $known
                ? 'Stay: repairs come before anything optional'
                : 'Stay: your balance must cover repairs first; season costs unknown';
        }

        return $known ? 'Free cash does not cover it' : 'Your balance does not cover it; season costs unknown';
    }

    private static function affordReason(EngineerInputs $in): string
    {
        $subject = $in->outlook['known'] ? 'Free cash' : 'Your balance';
        $tail = self::objectiveIs($in, SeasonObjective::STAY) ? ' and the forced repairs' : '';
        $note = $in->outlook['known'] ? '' : '; season costs unknown';

        return $subject . ' covers it' . $tail . $note;
    }

    private static function spendable(EngineerInputs $in): int
    {
        return self::free($in) ?? $in->cash;
    }

    private static function free(EngineerInputs $in): ?int
    {
        return $in->outlook['known'] ? $in->outlook['free_cash'] : null;
    }

    private static function objectiveIs(EngineerInputs $in, string $objective): bool
    {
        return $in->objective['objective'] === $objective;
    }

    /**
     * @param ?array{label: string, href: string} $action
     * @param ?Choice $choice
     * @return Line
     */
    public static function line(
        string $key,
        string $answer,
        string $reason,
        ?string $anchor = null,
        ?string $figure = null,
        string $tone = 'ink',
        ?array $action = null,
        ?array $choice = null,
    ): array {
        $line = [
            'key' => $key,
            'answer' => $answer,
            'figure' => $figure,
            'reason' => $reason,
            'anchor' => $anchor,
            'tone' => $tone,
            'action' => $action,
            'step' => self::STEPS[$key],
        ];

        return $choice === null ? $line : $line + ['choice' => $choice];
    }

    /**
     * @return Choice
     */
    private static function choice(EngineerInputs $in, string $item, ?string $chosen): array
    {
        return ['item' => $item, 'chosen' => $chosen, 'season' => $in->season, 'race' => $in->race];
    }
}
