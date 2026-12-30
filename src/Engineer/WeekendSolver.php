<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Service\CarWearService;
use App\Service\WearAdvisorService;
use Closure;

/**
 * The best plan for this weekend and the season after it, with every weekend option planned in full: no testing,
 * testing before the car update, testing after it, each with and without letting a part smoke, and each at the Clear
 * Track Risk that suits it.
 *
 * A season is one sequence of steps per part. PartSchedule finds the best one for a part at given prices, SeasonMix
 * finds the prices: what a dollar is worth before each race, and what a point of car strength is, for all the parts
 * together to live within the money. New prices bring new sequences and those bring new prices, until nothing is
 * left to gain. The prices also give a limit no plan can beat, which says when to stop looking.
 *
 * Stay keeps the season as strong as the car it holds, unless that costs more than twice what the places pay.
 * Promote gains all the places its money can buy.
 *
 * @phpstan-import-type Step from PartSchedule
 * @phpstan-import-type Race from WeekendProblem
 * @phpstan-type Swap array{part: string, cost: int, level: int, kind: string}
 * @phpstan-type Row array{race: int, track_name: ?string, replaced: list<Swap>, repairs: int, running: int,
 *   income: int, balance: int, wear_known: bool}
 * @phpstan-type Scenario array{
 *   test: 'none'|'first'|'after', laps: int, smokes: bool, ctr: int, later: int, rate: float,
 *   prices: list<float>, score: float, limit: float, steps: array<string, list<Step>>, rows: non-empty-list<Row>,
 *   spend: int, place_now: float, place: float, strength: float, held: float, tested: float, end: int,
 *   tax: int, headroom: int,
 *   race_wear: array<string, float>, ctr_next: ?CtrStep}
 * @phpstan-type CtrStep array{ctr: int, gain: int, cost: int}
 * @phpstan-type Season array{worth: float, uses: list<float>, steps: list<Step>}
 * @phpstan-type Mix array{ctr: int, later: int, seasons: array<string, non-empty-list<Season>>, room: list<float>,
 *   fine: list<float>, prices: list<float>, limit: float}
 * @phpstan-type Solved array{options: non-empty-list<Scenario>, advised: int, chosen: int, target: int,
 *   target_kind: 'cushion'|'reserve'|'reserve_out_of_reach'}
 */
final class WeekendSolver
{
    public const int SESSION_COST = 1_000_000;
    /** GPRO refuses a session while a part is above this, in tenths. */
    private const int TEST_LIMIT = 900;
    private const int LONGEST_STINT = 50;
    public const int SHORTEST_STINT = 5;
    /** GPRO takes 25 % of what a manager holds above this when the season ends (Rules 7.3.2). */
    public const int TAX_FREE = 50_000_000;
    public const float TAX = 0.25;
    /** Options closer than this are a tie: the model is not that precise, so the quieter one wins. */
    public const int TIE = 100_000;
    /** Near the relegation line a place also keeps the division, worth about as much again as its prize money. */
    private const int RAISED = 2;
    /** Stay gives strength up rather than pay more than this many times a place's prize for it. */
    private const float DEAREST_STAY = 2.0;
    /** Promote pays up to this many times a place's prize for it. */
    public const float DEAREST_PROMOTE = 6.0;
    private const int SEASON = 17;
    private const int CTR_STEP = 10;
    /** Promote keeps this share of what it started the season with, when that is within reach. */
    public const float RESERVE = 0.5;
    /** Sums are kept in millions, so money and strength are of a size. */
    private const float MILLION = 1_000_000.0;
    /** What a dollar over the money costs: more than any plan can make of it. */
    private const float SHORT = 100_000.0;
    /** Prices and seasons are traded until less than this is left to gain, in millions, or this many times. */
    private const float CLOSE = 0.002;
    private const int TRADES = 30;
    /** How many pairs of risks an option plans at most, how far apart this race's, and how many millions end it. */
    private const int TRIES = 20;
    private const int APART = 3;
    private const float NEAR_ENOUGH = 0.05;
    /** Seconds the options share: past its part, one takes the best plan it has. A page waits, maybe on a slow host. */
    public const float PATIENCE = 4.0;
    /** How many seasons a part, and branches a mix, are tried at most. */
    private const int NEAR = 150;
    private const int BRANCHES = 800;
    /** How often the worth of a place is brought in line with what the plan pays for one. */
    private const int SETTLES = 6;
    /** Schedules are reused between options; past this many they only hold memory. */
    private const int KEPT_SCHEDULES = 400;

    private readonly int $count;
    /** @var list<array<string, float>> base wear by race, then part; an unknown track takes the known average */
    private readonly array $base;
    /** @var list<array<string, float>> PHA one level adds by race, then part */
    private readonly array $value;
    /** @var array<string, float> */
    private readonly array $averageBase;
    /** @var array<string, float> */
    private readonly array $averageValue;
    private readonly int $perPlace;
    private readonly float $perPha;
    /** The strength the races left must average, against today's car, for Stay to end level with the car it holds. */
    private readonly float $owed;
    /** @var list<float> how much stronger today's car is, by race, than the one the income was earned with */
    private readonly array $ahead;
    /** @var array<string, PartSchedule> */
    private array $futures = [];
    /** @var array<string, array<int, float>> */
    private array $terminals = [];
    /** @var array<string, list<array<int, int>>> */
    private array $wears = [];
    /** Dollars a place in one race is worth to a team that starts next season with the levels this one leaves. */
    private float $rate;
    private int $later = 0;
    /** @var list<float> of money before each race and after the last, of untaxed money, then of strength under Stay */
    private array $prices;
    /** @var list<float> what a dollar paid for parts before each race counts for */
    private array $dear = [];
    /** @var list<float> what a dollar of prize money lost in each race counts for, its places included */
    private array $lost = [];
    /** @var list<float> dollars a point of PHA is worth in each race */
    private array $points = [];
    /** What the last race must leave in the bank. */
    private int $target;
    /** @var 'cushion'|'reserve'|'reserve_out_of_reach' */
    private string $targetKind = 'cushion';

    /**
     * @param array<string, array{power: int|float, handling: int|float, acceleration: int|float}> $contribution
     *        PHA points one level of each part adds
     */
    public function __construct(
        private readonly WeekendProblem $p,
        private readonly CarWearService $wear,
        private readonly array $contribution,
    ) {
        $this->count = count($p->races);
        $this->perPlace = PrizeTable::perPlace($p->division) ?: PrizeTable::perPlace('Rookie');
        $this->perPha = Worth::placesPerPha($p->division);
        $this->averageBase = $this->averageBase([...$p->season, ...$p->races]);
        $this->base = array_map(fn (array $r): array => ($r['base'] ?? []) + $this->averageBase, $p->races);
        $this->value = array_map(fn (array $r): array => $this->levelValue($r['demand']), $p->races);
        $season = array_map(fn (array $r): array => $this->levelValue($r['demand']), $p->season ?: $p->races);
        $average = [];
        foreach (array_keys($p->parts) as $part) {
            $average[$part] = array_sum(array_column($season, $part)) / count($season);
        }
        $this->averageValue = $average;
        $this->ahead = array_map(fn (array $value): float => $this->gap($value, $p->raced->usual), $this->value);
        $this->owed = $this->owed();
        $this->target = $p->committed;
        $this->rate = self::DEAREST_STAY * $this->perPlace;
        $this->prices = array_fill(0, $this->count + 3, 0.0);
        $this->priceAt($this->prices, 0);
    }

    /**
     * Every option, the one the engineer would pick, and the one the manager's own choices leave in force.
     *
     * @return Solved
     */
    public function solve(float $patience = self::PATIENCE): array
    {
        $until = hrtime(true) / 1e9 + $patience;
        $reserve = (int) ceil(($this->p->seasonStart ?? 0) * self::RESERVE);
        if ($this->p->promoting() && $reserve > $this->p->committed) {
            $this->target = $reserve;
            $this->targetKind = 'reserve';
        }
        $this->settle();
        $free = $this->freely($until);
        if ($this->targetKind === 'reserve' && array_all($free, static fn (array $o): bool => $o['headroom'] < 0)) {
            $this->target = $this->p->committed;
            $this->targetKind = 'reserve_out_of_reach';
            $this->settle();
            $free = $this->freely($until);
        }
        $options = $this->bothWays($free, $until);

        return [
            'options' => $options,
            'advised' => self::best($options, null, null),
            'chosen' => self::best($options, $this->p->testing, $this->p->smoking),
            'target' => $this->target,
            'target_kind' => $this->targetKind,
        ];
    }

    /**
     * Every session with parts free to smoke or not, whichever is best.
     *
     * @return non-empty-list<Scenario>
     */
    private function freely(float $until): array
    {
        $sessions = $this->sessions();
        $options = [];
        foreach ($sessions as $i => [$test, $laps]) {
            // The weekend without a test comes first and is the usual advice: it may take half the time.
            $left = $i === 0 ? 2 : 2 * count($sessions) - $i;
            $options[] = $this->option($test, $laps, true, self::share($until, $left))
                ?? throw new \LogicException('No risk to plan the weekend at');
        }

        return $options;
    }

    /**
     * Each session the other way round too, for the manager to choose: nothing smokes, or the part it costs least to
     * let go.
     *
     * @param non-empty-list<Scenario> $free
     * @return non-empty-list<Scenario>
     */
    private function bothWays(array $free, float $until): array
    {
        if ($this->p->locked) {
            return $free;
        }
        $options = [];
        foreach ($free as $i => $option) {
            [$test, $laps] = [$option['test'], $option['laps']];
            $this->priceAt($option['prices'], $option['later']);
            $smoker = $option['smokes'] ? false : $this->smoker($test, $laps);
            $other = $smoker === null
                ? null
                : $this->option($test, $laps, $smoker, self::share($until, count($free) - $i));
            array_push($options, ...match (true) {
                $other === null => [$option],
                $option['smokes'] => [$other, $option],
                default => [$option, $other],
            });
        }

        return $options;
    }

    /** When the next of $left options has had its part of the time. */
    private static function share(float $until, int $left): float
    {
        $now = hrtime(true) / 1e9;

        return $now + max(0.0, $until - $now) / $left;
    }

    /**
     * The worn part it costs least to let smoke this race. Null when none reaches 100 % without a likely break, and
     * when the manager wants none to.
     *
     * @param 'none'|'first'|'after' $test
     */
    private function smoker(string $test, int $laps): ?string
    {
        $pick = null;
        $least = -INF;
        foreach ($this->p->smoking === 'skip' ? [] : array_keys($this->p->parts) as $part) {
            $limits = $this->smokesAt($part, $test, $laps) ? $this->limits($test, $laps, $part)[0] : [];
            if ($limits !== [] && max($limits) > $least) {
                [$pick, $least] = [$part, max($limits)];
            }
        }

        return $pick;
    }

    /** @param 'none'|'first'|'after' $test */
    private function smokesAt(string $part, string $test, int $laps): bool
    {
        return array_any($this->risks(), function (int $ctr) use ($part, $test, $laps): bool {
            [$schedule, $wear] = $this->first($part, $test, $laps, $part, $ctr);

            return $schedule->score(0, $this->p->parts[$part]['level'], $wear) > -INF;
        });
    }

    /** Dollars one place in one race is worth when it is driven for. */
    public function perPlaceDriven(): float
    {
        return $this->worthOfPlace() * (!$this->p->promoting() && $this->p->raised ? self::RAISED : 1);
    }

    /**
     * Takes up a plan solved earlier, so the questions below are asked on its terms.
     *
     * @param Scenario $scenario
     */
    public function resume(array $scenario): void
    {
        $this->reprice($scenario['rate']);
        $this->priceAt($scenario['prices'], $scenario['later']);
    }

    /**
     * What to do with one part at a risk and test wear of the caller's choosing, on the terms of a resumed plan: the
     * Cockpit's swap card asks at its own sliders.
     *
     * @param Scenario $scenario
     * @return Step
     */
    public function swapAt(array $scenario, string $part, int $ctr, float $testingWear): array
    {
        if ($scenario['test'] === 'none' && $testingWear <= 0.0 && $ctr === $scenario['ctr']) {
            return $scenario['steps'][$part][0];
        }
        $schedule = $this->now($part, $ctr, self::tenths($testingWear), PartSchedule::LIMIT, false);

        return $schedule->path(0, $this->p->parts[$part]['level'], $this->start($part))[0];
    }

    /**
     * What extra wear in the next race costs over the rest of a resumed plan's season, its car update decided.
     * Null when it takes a part that would finish to 100 %, named in $blocking.
     *
     * @param Scenario $scenario
     * @param Closure(string, int): float $extra wear by part and level
     */
    public function costOfWear(array $scenario, Closure $extra, ?string &$blocking = null): ?int
    {
        $cost = 0.0;
        foreach ($scenario['steps'] as $part => $steps) {
            $step = $steps[0];
            if ($step['kind'] === 'smoke' || $step['beyond']) {
                continue;
            }
            // Rounded up: a part a hair past 99 % reads 100 % on GPRO.
            $end = $step['end'] + (int) ceil(round($extra($part, $step['level']) * 10, 6));
            if ($end > PartSchedule::LIMIT) {
                $blocking = $part;

                return null;
            }
            if ($this->count > 1) {
                $future = $this->future($part);
                $cost += $future->score(0, $step['level'], $step['end']) - $future->score(0, $step['level'], $end);
            }
        }

        return (int) round(max(0.0, $cost) / $this->dear[0]);
    }

    /** The most laps a session can run on the car as it is; under the shortest stint GPRO won't start one. */
    public function lapsBeforeUpdate(): int
    {
        $session = $this->p->session;
        if ($session === null) {
            return 0;
        }
        $laps = $session['laps'];
        foreach ($this->p->parts as $part => $row) {
            $rate = $session['rates'][$part] ?? 0.0;
            $start = (float) $row['start'];
            if (WearAdvisorService::percent($start) > self::TEST_LIMIT / 10) {
                return 0;
            }
            if ($rate > 0) {
                $laps = min(
                    $laps,
                    (int) floor((self::TEST_LIMIT / 10 - $start) / $rate) + self::LONGEST_STINT,
                    (int) floor((PartSchedule::LIMIT / 10 - $start) / $rate),
                );
            }
        }
        if ($laps < $session['laps']) {
            $laps -= $laps % self::SHORTEST_STINT;
        }

        return max(0, $laps);
    }

    /**
     * The sessions worth planning: none, on the car as it is, and on the car once updated.
     *
     * @return non-empty-list<array{'none'|'first'|'after', int}>
     */
    private function sessions(): array
    {
        $out = [['none', 0]];
        if ($this->p->session === null) {
            return $out;
        }
        $first = $this->lapsBeforeUpdate();
        if ($first >= min(self::SHORTEST_STINT, $this->p->session['laps'])) {
            $out[] = ['first', $first];
        }
        if (!$this->p->locked) {
            $out[] = ['after', $this->p->session['laps']];
        }

        return $out;
    }

    /**
     * The option to take: the best score among those the money can carry, or the least short when none can. What the
     * manager asked for goes first, unless no option has it.
     *
     * @param non-empty-list<Scenario> $options
     * @param ?string $testing 'do' or 'skip' when the manager decided
     * @param ?string $smoking the same for letting a part smoke
     */
    public static function best(array $options, ?string $testing, ?string $smoking): int
    {
        $allowed = array_filter($options, static fn (array $o): bool => match ($testing) {
            'do' => $o['test'] !== 'none',
            'skip' => $o['test'] === 'none',
            default => true,
        });
        $allowed = $allowed === [] ? $options : $allowed;
        if ($smoking !== null) {
            $asked = array_filter($allowed, static fn (array $o): bool => $o['smokes'] === ($smoking === 'do'));
            $allowed = $asked === [] ? $allowed : $asked;
        }
        $affordable = array_filter($allowed, static fn (array $o): bool => $o['headroom'] >= 0);
        if ($affordable === []) {
            $headroom = array_column($allowed, 'headroom');

            return array_keys($allowed)[(int) array_search(max($headroom), $headroom, true)];
        }
        uasort($affordable, static fn (array $a, array $b): int => [$a['test'] !== 'none', $a['smokes']]
            <=> [$b['test'] !== 'none', $b['smokes']]);

        $pick = null;
        foreach ($affordable as $i => $option) {
            if ($pick === null || $option['score'] > $options[$pick]['score'] + self::TIE) {
                $pick = $i;
            }
        }

        return (int) $pick;
    }

    /**
     * Under Stay a place is worth what the plan pays to keep the last of its strength: from its prize to twice that.
     * Next season's levels are valued at it, and what they are worth moves the plan, so the two are brought together.
     * Promote knows what it pays, and leaves the levels at what a season could keep up.
     */
    private function settle(): void
    {
        for ($i = 0; $i < self::SETTLES && !$this->p->promoting(); $i++) {
            [$limits] = $this->limits('none', 0, true);
            if ($limits === []) {
                return;
            }
            $pair = (int) array_search(max($limits), $limits, true);
            $mix = $this->mix('none', 0, true, intdiv($pair, 1000), $pair % 1000);
            $next = $this->perPlace + $mix['prices'][$this->count + 2] * self::MILLION / $this->perPha;
            if (abs(log($next / $this->rate)) < 0.05) {
                return;
            }
            $this->reprice($i < 2 ? $next : sqrt($next * $this->rate));
        }
    }

    private function reprice(float $rate): void
    {
        $this->rate = $rate;
        $this->futures = [];
        $this->priceAt($this->prices, $this->later);
    }

    /**
     * Puts prices in force. A dollar paid before a race is missing there and before every later one; a dollar the
     * race itself brings or costs, only before the later ones. Where the season ends taxed, it counts for less.
     *
     * @param list<float> $prices
     */
    private function priceAt(array $prices, int $later): void
    {
        $this->prices = $prices;
        $this->later = $later;
        $scarce = $prices[$this->count] - $prices[$this->count + 1];
        $dear = [];
        $lost = [];
        $points = [];
        for ($i = $this->count - 1; $i >= 0; $i--) {
            $lost[] = $this->perPlaceDriven() / $this->perPlace + $scarce;
            $points[] = $this->perPha * ($this->worthOfPlace() + $this->perPlace * $scarce)
                + ($prices[$this->count + 2] ?? 0.0) * self::MILLION;
            $scarce += $prices[$i];
            $dear[] = 1.0 + $scarce;
        }
        $this->dear = array_reverse($dear);
        $this->lost = array_reverse($lost);
        $this->points = array_reverse($points);
    }

    /** Dollars a place gained with the car is worth: its prize, or whatever Promote is ready to pay. */
    private function worthOfPlace(): float
    {
        return (float) $this->perPlace * ($this->p->promoting() ? self::DEAREST_PROMOTE : 1);
    }

    /**
     * One session at the risks that suit it. The prices in force give every pair of risks, this race's and the later
     * ones', a limit; the pairs are planned from the highest on, until no other could beat the best plan found.
     *
     * @param 'none'|'first'|'after' $test
     * @param bool|string $smoking whether a part may smoke this race, or the part that has to
     * @return ?Scenario null when that part cannot
     */
    private function option(string $test, int $laps, bool|string $smoking, float $until): ?array
    {
        [$limits, $unearned] = $this->limits($test, $laps, $smoking);
        $best = null;
        $most = -INF;
        for ($i = 0; $i < self::TRIES && $limits !== []; $i++) {
            $pair = (int) array_search(max($limits), $limits, true);
            if ($limits[$pair] <= $most + self::NEAR_ENOUGH || ($best !== null && hrtime(true) / 1e9 > $until)) {
                break;
            }
            [$ctr, $later] = [intdiv($pair, 1000), $pair % 1000];
            foreach (range($ctr - self::APART + 1, $ctr + self::APART - 1) as $like) {
                unset($limits[$like * 1000 + $later]);
            }
            $mix = $this->mix($test, $laps, $smoking, $ctr, $later);
            if ($i === 0) {
                // The first pair was guessed at the prices of another session; these are its own.
                $this->priceAt($mix['prices'], $later);
                [$own, $unearned] = $this->limits($test, $laps, $smoking);
                foreach ($limits as $other => $limit) {
                    $limits[$other] = min($limit, $own[$other]);
                }
            }
            $toll = $this->haste($ctr) + $unearned[$pair];
            $plan = $mix['limit'] - $toll <= $most
                ? null
                : $this->whole($mix, $most + $toll, $test, $laps, $smoking);
            if ($plan !== null) {
                [$best, $worth] = $plan;
                $most = $worth - $toll;
            }
        }
        if ($best !== null) {
            $this->priceAt($best['prices'], $best['later']);
        }

        return $best;
    }

    /** Under Stay a risk has to earn its keep: between plans as good as each other the calmer one wins. In millions. */
    private function haste(int $ctr): float
    {
        return $this->p->promoting() ? 0.0 : self::TIE / self::MILLION * $ctr / max(1, $this->p->energyCap);
    }

    /**
     * What no plan can beat at each pair of risks, at the prices in force: in millions, by 1000 x this race's risk
     * + the later races'. Wear is never a gain: Stay replaces a part only once it is worn, and more risk brings that
     * day closer, so what a part would make of wearing sooner is taken off, and given apart. A pair at which the part
     * that has to smoke cannot is left out.
     *
     * @param 'none'|'first'|'after' $test
     * @return array{array<int, float>, array<int, float>}
     */
    private function limits(string $test, int $laps, bool|string $smoking): array
    {
        [$prices, $was] = [$this->prices, $this->later];
        $limits = [];
        $unearned = [];
        $calmest = [];
        foreach ($this->count > 1 ? $this->ctrSteps() : [0] as $later) {
            $this->priceAt($prices, $later);
            $calmer = $calmest;
            $seen = [];
            foreach ($this->risks() as $ctr) {
                $limit = $this->aside($test, $laps, $ctr, $later) - $this->haste($ctr);
                foreach ($this->room($test, $laps, $ctr, $later) as $r => $room) {
                    $limit += $prices[$r] * $room;
                }
                $parts = $this->partsAt($test, $laps, $smoking, $ctr);
                foreach ($parts as $part => $worth) {
                    if ($worth > -INF) {
                        $calmer[$part] = min($worth, $calmer[$part] ?? INF);
                        $calmest[$part] = isset($seen[$part]) ? $calmest[$part] : $calmer[$part];
                        $seen[$part] = true;
                    }
                }
                if (in_array(-INF, $parts, true)) {
                    continue;
                }
                $limits[$ctr * 1000 + $later] = $limit + array_sum($calmer) / self::MILLION;
                $unearned[$ctr * 1000 + $later] = (array_sum($parts) - array_sum($calmer)) / self::MILLION;
            }
        }
        $this->priceAt($prices, $was);

        return [$limits, $unearned];
    }

    /** @return non-empty-list<int> this race's; on a track where risk gains nothing, none is taken */
    private function risks(): array
    {
        return $this->gains([$this->p->races[0]]) ? range(0, $this->p->energyCap) : [0];
    }

    /**
     * What each part can add at the prices in force, against today's car kept as it is, in dollars.
     *
     * @param 'none'|'first'|'after' $test
     * @return array<string, float>
     */
    private function partsAt(string $test, int $laps, bool|string $smoking, int $ctr): array
    {
        $parts = [];
        foreach ($this->p->parts as $part => $row) {
            [$schedule, $wear] = $this->first($part, $test, $laps, $smoking, $ctr);
            $parts[$part] = $schedule->score(0, $row['level'], $wear);
            foreach ($this->points as $i => $point) {
                $parts[$part] -= $point * $this->value[$i][$part] * $row['level'];
            }
        }

        return $parts;
    }

    /**
     * The first race of a part's season at a session and a risk, and the wear the part comes to it with.
     *
     * @param 'none'|'first'|'after' $test
     * @return array{PartSchedule, int}
     */
    private function first(string $part, string $test, int $laps, bool|string $smoking, int $ctr): array
    {
        $wear = $test === 'none' ? 0 : $this->sessionWear($part, $laps);

        return [
            $this->now(
                $part,
                $ctr,
                $test === 'after' ? $wear : 0,
                $test === 'after'
                    ? self::TEST_LIMIT - $this->sessionWear($part, max(0, $laps - self::LONGEST_STINT))
                    : PartSchedule::LIMIT,
                $smoking,
            ),
            $this->start($part) + ($test === 'first' ? $wear : 0),
        ];
    }

    private function sessionWear(string $part, int $laps): int
    {
        return self::tenths(($this->p->session['rates'][$part] ?? 0.0) * $laps);
    }

    /**
     * What a weekend is worth before any part is looked at, in millions: its risks and its session.
     *
     * @param 'none'|'first'|'after' $test
     */
    private function aside(string $test, int $laps, int $ctr, int $later): float
    {
        $worth = -(float) $this->fee($test);
        foreach ($this->p->races as $i => $race) {
            $worth += $this->perPlaceDriven() * $this->p->placesPerCtr($race) * ($i === 0 ? $ctr : $later);
        }

        return ($worth + $this->tested($test, $laps) * $this->worthOfPlace() * $this->perPha) / self::MILLION;
    }

    /** @param 'none'|'first'|'after' $test */
    private function fee(string $test): int
    {
        return $test === 'none' ? 0 : $this->p->session['cost'] ?? 0;
    }

    /** @param 'none'|'first'|'after' $test */
    private function tested(string $test, int $laps): float
    {
        return $test === 'none' ? 0.0 : array_sum(Worth::testing($this->p->division, $laps, $this->count));
    }

    /**
     * What the parts may use, in millions: the money before each race and after the last; what they must use for the
     * season to end untaxed, as a room below zero; and under Stay the strength they may give up.
     *
     * @param 'none'|'first'|'after' $test
     * @return list<float>
     */
    private function room(string $test, int $laps, int $ctr, int $later): array
    {
        $room = [];
        foreach ($this->money([], $ctr, $later, $test, $laps)['room'] as $i => $left) {
            // Whole dollars are rounded race by race.
            $room[] = ($left - $i) / self::MILLION;
        }
        $room[] = (self::TAX_FREE - $this->p->bonus - $this->target - $left) / self::MILLION;
        if (!$this->p->promoting()) {
            $room[] = $this->tested($test, $laps) - $this->owed * $this->count;
        }

        return $room;
    }

    /**
     * The prices at which the parts live within the money for one session at one pair of risks, and the seasons
     * that are best for a part on the way there.
     *
     * @param 'none'|'first'|'after' $test
     * @return Mix
     */
    private function mix(string $test, int $laps, bool|string $smoking, int $ctr, int $later): array
    {
        $room = $this->room($test, $laps, $ctr, $later);
        $fine = [...array_fill(0, $this->count + 1, self::SHORT), self::TAX];
        if (!$this->p->promoting()) {
            $fine[] = (self::DEAREST_STAY - 1) * $this->perPlace * $this->perPha / self::MILLION;
        }

        $this->priceAt($this->prices, $later);
        $seasons = [];
        foreach (array_keys($this->p->parts) as $part) {
            $seasons[$part] = [$this->seasonOf($part, $test, $laps, $smoking, $ctr)];
        }
        $limit = INF;
        for ($i = 0; true; $i++) {
            $split = SeasonMix::split($seasons, $room, $fine);
            $this->priceAt($split['prices'], $later);
            $gain = 0.0;
            foreach ($seasons as $part => $known) {
                $season = $this->seasonOf($part, $test, $laps, $smoking, $ctr);
                $more = $season['worth'] - SeasonMix::priced($season, $split['prices']) - $split['parts'][$part];
                if ($more > 0.0) {
                    $gain += $more;
                    if (!in_array($season, $known, true)) {
                        $seasons[$part][] = $season;
                    }
                }
            }
            $limit = min($limit, $split['worth'] + $gain);
            if ($gain < self::CLOSE || $i === self::TRADES) {
                break;
            }
        }
        return [
            'ctr' => $ctr,
            'later' => $later,
            'seasons' => $seasons,
            'room' => $room,
            'fine' => $fine,
            'prices' => $split['prices'],
            'limit' => $limit + $this->aside($test, $laps, $ctr, $later),
        ];
    }

    /**
     * The best plan that gives each part one season, or null when none beats $beat. At the prices of a mix a season
     * can only be in a better plan if it comes as close to its part's best as the plan at hand to the limit, and few
     * do: those are all tried.
     *
     * @param Mix $mix
     * @param float $beat in millions
     * @param 'none'|'first'|'after' $test
     * @return array{Scenario, float}|null the plan and its worth, in millions, less what it is fined for
     */
    private function whole(array $mix, float $beat, string $test, int $laps, bool|string $smoking): ?array
    {
        $aside = $this->aside($test, $laps, $mix['ctr'], $mix['later']);
        $seasons = $mix['seasons'];
        $tries = self::BRANCHES;
        $best = null;
        $worth = $beat - $aside;
        $pick = SeasonMix::whole($seasons, $mix['room'], $mix['fine'], $worth, $tries);
        if ($pick !== null) {
            $best = array_map(static fn (array $known, int $k): array => $known[$k], $seasons, $pick);
            $worth = SeasonMix::worth($seasons, $mix['room'], $mix['fine'], $pick);
        }
        $this->priceAt($mix['prices'], $mix['later']);
        $parts = array_keys($seasons);
        for ($share = 1 / 16; $share <= 1.0; $share *= 2) {
            $near = $this->near($mix, max(0.0, $mix['limit'] - $aside - $worth) * $share, $test, $laps, $smoking);
            $pick = $near === null ? null : SeasonMix::whole($near, $mix['room'], $mix['fine'], $worth, $tries);
            if ($near === null || $tries <= 0) {
                break;
            }
            if ($pick !== null) {
                $best = array_map(static fn (array $known, int $k): array => $known[$k], $near, $pick);
                $worth = SeasonMix::worth($near, $mix['room'], $mix['fine'], $pick);
            }
        }

        return $best === null ? null : [$this->scenario(
            array_combine($parts, array_column($best, 'steps')),
            $test,
            $laps,
            $smoking,
            $mix['ctr'],
            $aside + array_sum(array_column($best, 'worth')),
            $mix['limit'],
        ), $aside + $worth];
    }

    /**
     * Every season that comes within $slack millions of its part's best at the prices in force; null when they are
     * too many to try.
     *
     * @param Mix $mix
     * @param 'none'|'first'|'after' $test
     * @return array<string, non-empty-list<Season>>|null
     */
    private function near(array $mix, float $slack, string $test, int $laps, bool|string $smoking): ?array
    {
        $near = [];
        foreach ($this->p->parts as $part => $row) {
            [$schedule, $wear] = $this->first($part, $test, $laps, $smoking, $mix['ctr']);
            $paths = $schedule->near($row['level'], $wear, $slack * self::MILLION, self::NEAR);
            if ($paths === null || $paths === []) {
                return null;
            }
            $near[$part] = array_map(
                fn (array $steps): array => $this->season($part, $steps, $mix['ctr'], $schedule->extra),
                $paths,
            );
        }

        return $near;
    }

    /**
     * A part's best season at the prices in force.
     *
     * @param 'none'|'first'|'after' $test
     * @return Season
     */
    private function seasonOf(string $part, string $test, int $laps, bool|string $smoking, int $ctr): array
    {
        [$schedule, $wear] = $this->first($part, $test, $laps, $smoking, $ctr);

        return $this->season($part, $schedule->path(0, $this->p->parts[$part]['level'], $wear), $ctr, $schedule->extra);
    }

    /**
     * What one part's steps add and use, in millions.
     *
     * @param list<Step> $steps
     * @param int $tested wear a session puts on the updated part, in tenths
     * @return Season
     */
    private function season(string $part, array $steps, int $ctr, int $tested): array
    {
        $strength = 0.0;
        $cost = 0;
        $smoke = 0.0;
        $used = 0.0;
        $uses = [];
        foreach ($steps as $i => $step) {
            $stronger = $this->value[$i][$part] * ($step['level'] - $this->p->parts[$part]['level']);
            $smoked = $this->smokeOf($part, $step, $i, $ctr, $tested);
            $strength += $stronger;
            $cost += $step['cost'];
            $smoke += $smoked * $this->perPlaceDriven() / $this->perPlace;
            $used += $step['cost'];
            $uses[] = $used / self::MILLION;
            $used += $smoked - $stronger * $this->perPha * $this->perPlace;
        }
        $uses[] = $used / self::MILLION;
        $uses[] = -$used / self::MILLION;
        if (!$this->p->promoting()) {
            $uses[] = -$strength;
        }
        $kept = $this->terminal($part)[$steps[$this->count - 1]['level']] ?? 0.0;

        return [
            'worth' => ($strength * $this->perPha * $this->worthOfPlace() - $cost - $smoke + $kept)
                / self::MILLION,
            'uses' => $uses,
            'steps' => $steps,
        ];
    }

    /**
     * The prize money a smoking step is expected to cost in its race.
     *
     * @param Step $step
     */
    private function smokeOf(string $part, array $step, int $race, int $ctr, int $tested): int
    {
        if ($step['kind'] !== 'smoke') {
            return 0;
        }
        $wear = $this->wearTable($part, $race === 0 ? $ctr : $this->later)[$race][$step['level']];

        $start = min(PartSchedule::LIMIT, $step['start'] + ($race === 0 ? $tested : 0));

        return $this->smokePrice($this->p->races[$race], $start, $wear) ?? 0;
    }

    /** @param list<Race> $races */
    private function gains(array $races): bool
    {
        return array_any($races, fn (array $race): bool => $this->p->placesPerCtr($race) > 0.0);
    }

    /** @return non-empty-list<int> */
    private function ctrSteps(): array
    {
        $cap = $this->gains(array_slice($this->p->races, 1)) ? $this->p->energyCap : 0;

        return array_values(array_unique([...range(0, $cap, min(self::CTR_STEP, max(1, $cap))), $cap]));
    }

    /**
     * What a set of part plans comes to.
     *
     * @param array<string, list<Step>> $steps
     * @param 'none'|'first'|'after' $test
     * @param float $worth in millions
     * @param float $limit in millions
     * @return Scenario
     */
    private function scenario(
        array $steps,
        string $test,
        int $laps,
        bool|string $smoking,
        int $ctr,
        float $worth,
        float $limit,
    ): array {
        $money = $this->money($steps, $ctr, $this->later, $test, $laps);
        $strength = ($this->strength($steps) + $this->tested($test, $laps)) / $this->count;
        $held = $strength - $this->owed;
        $worth -= $money['tax'] / self::MILLION;
        if (!$this->p->promoting()) {
            $worth += min(0.0, $held) * $this->count * (self::DEAREST_STAY - 1) * $this->perPlace * $this->perPha
                / self::MILLION;
        }
        $next = min($this->p->energyCap, $ctr + self::CTR_STEP);
        $dearer = array_sum(array_map(
            static fn (float $now, float $then): float => max(0.0, $now - $then),
            $this->partsAt($test, $laps, $smoking, $ctr),
            $this->partsAt($test, $laps, $smoking, $next),
        ));
        $now = $this->perPlace * $this->lost[0] / $this->dear[0];
        $wears = [];
        foreach ($this->p->parts as $part => $row) {
            $wears[$part] = (float) $this->wearTable($part, $ctr)[0][$row['level']] / 10;
        }

        return [
            'test' => $test,
            'laps' => $laps,
            'smokes' => array_any($steps, static fn (array $s): bool => $s[0]['kind'] === 'smoke'),
            'ctr' => $ctr,
            'later' => $this->later,
            'rate' => $this->rate,
            'prices' => $this->prices,
            'score' => $worth * self::MILLION,
            // What no plan for this session at these risks can beat.
            'limit' => $limit * self::MILLION,
            'steps' => $steps,
            'rows' => $money['rows'],
            'spend' => $money['rows'][0]['repairs'] + $this->fee($test),
            // What a place gained this race, and in a race to come, is worth in today's money.
            'place_now' => $now,
            'place' => $this->perPlace * array_sum($this->lost) / $this->count / $this->dear[0],
            'strength' => $strength,
            // Against the car Stay holds, what was raced since counted in.
            'held' => $held,
            // PHA a race the session adds, from the race it lands in on.
            'tested' => $this->tested($test, $laps) / max(1, $this->count - Worth::TEST_DELAY),
            'end' => $money['end'],
            'tax' => $money['tax'],
            'headroom' => min($money['room']),
            'race_wear' => $wears,
            'ctr_next' => $next === $ctr || $dearer === INF ? null : [
                'ctr' => $next,
                'gain' => (int) round($now * $this->p->placesPerCtr($this->p->races[0]) * ($next - $ctr)),
                'cost' => (int) round($dearer / $this->dear[0]),
            ],
        ];
    }

    /**
     * The balance after each race, and the room left before each one and after the last. An update is paid before the
     * race brings anything in: GPRO sells nothing on credit. Income follows the car: a stronger one, or more risk
     * than the income was earned at, finishes higher; a smoking part costs places.
     *
     * @param array<string, list<Step>> $steps none for today's car kept to the end
     * @param 'none'|'first'|'after' $test
     * @return array{rows: non-empty-list<Row>, end: int, tax: int, room: non-empty-list<int>}
     */
    private function money(array $steps, int $ctr, int $later, string $test, int $laps): array
    {
        $gained = $test === 'none' ? [] : Worth::testing($this->p->division, $laps, $this->count);
        $balance = $this->p->cash;
        $rows = [];
        $room = [];
        foreach ($this->p->races as $i => $race) {
            $replaced = [];
            $repairs = 0;
            $smoke = 0;
            foreach ($steps as $part => $path) {
                $step = $path[$i];
                if ($step['kind'] === 'smoke') {
                    $tested = $test === 'after' ? $this->sessionWear($part, $laps) : 0;
                    $smoke += $this->smokeOf($part, $step, $i, $ctr, $tested);
                } elseif ($step['kind'] !== 'keep') {
                    $replaced[] = [
                        'part' => $part,
                        'cost' => $step['cost'],
                        'level' => $step['level'],
                        'kind' => $step['kind'],
                    ];
                    $repairs += $step['cost'];
                }
            }
            $places = ($this->strengthAt($steps, $i) + $this->ahead[$i] + ($gained[$i] ?? 0.0)) * $this->perPha
                + (($i === 0 ? $ctr : $later) - $this->p->usualCtr) * $this->p->placesPerCtr($race);
            $income = $this->p->income + (int) round($places * $this->perPlace) - $smoke;
            $staff = $i === 0 ? $this->p->spend + $this->fee($test) : $this->p->habit;
            $running = $this->p->committed + $staff;
            // Never below what one race costs to run, once this weekend is paid.
            $room[] = $balance - $repairs - $staff - ($i === 0 ? 0 : max(0, $this->p->committed - $staff));
            $balance += $income - $running - $repairs;
            $rows[] = [
                'race' => $race['race'],
                'track_name' => $race['track_name'],
                'replaced' => $replaced,
                'repairs' => $repairs,
                'running' => $running,
                'income' => $income,
                'balance' => $balance,
                'wear_known' => $race['base'] !== null,
            ];
        }
        $room[] = $balance - $this->target;
        $end = $balance + $this->p->bonus;
        $tax = (int) round(max(0, $end - self::TAX_FREE) * self::TAX);

        return ['rows' => $rows, 'end' => $end - $tax, 'tax' => $tax, 'room' => $room];
    }

    /**
     * PHA-races the car gains on today's over the races left, each weighted by what its track asks.
     *
     * @param array<string, list<Step>> $steps
     */
    private function strength(array $steps): float
    {
        return array_sum(array_map(fn (int $i): float => $this->strengthAt($steps, $i), range(0, $this->count - 1)));
    }

    /** @param array<string, list<Step>> $steps */
    private function strengthAt(array $steps, int $race): float
    {
        $sum = 0.0;
        foreach ($steps as $part => $path) {
            $sum += $this->value[$race][$part] * ($path[$race]['level'] - $this->p->parts[$part]['level']);
        }

        return $sum;
    }

    /**
     * How much stronger today's car is than one of other levels.
     *
     * @param array<string, float> $value PHA one level of each part adds
     * @param array<string, int|float> $levels
     */
    private function gap(array $value, array $levels): float
    {
        $gap = 0.0;
        foreach ($this->p->parts as $part => $row) {
            $gap += $value[$part] * ($row['level'] - ($levels[$part] ?? $row['level']));
        }

        return $gap;
    }

    private function owed(): float
    {
        $held = $this->p->raced->held;
        $ahead = array_sum(array_map(fn (array $value): float => $this->gap($value, $held), $this->value));
        $demands = array_column($this->p->season, 'demand', 'race');
        foreach ($this->p->raced->since as $raced) {
            $value = $this->levelValue($demands[$raced['race']] ?? null);
            $ahead += $this->gap($value, $held) - $this->gap($value, $raced['levels']);
        }

        return -$ahead / $this->count;
    }

    private function now(string $part, int $ctr, int $extra, int $room, bool|string $smoking): PartSchedule
    {
        $next = $this->count > 1 ? $this->future($part) : null;

        return new PartSchedule(
            [$this->wearTable($part, $ctr)[0]],
            [$this->value[0][$part] * $this->points[0]],
            $this->p->prices[$part],
            $this->p->promoting(),
            [$smoking !== false || $this->p->locked ? $this->smoke(0) : null],
            $next === null ? $this->terminal($part) : [],
            $next,
            $extra,
            $room,
            $this->p->locked,
            [$this->dear[0]],
            $smoking === $part,
        );
    }

    /** A part's season after this race. */
    private function future(string $part): PartSchedule
    {
        if (count($this->futures) > self::KEPT_SCHEDULES) {
            $this->futures = [];
        }

        return $this->futures[$part . '|' . $this->later . '|' . implode('|', $this->prices)] ??= new PartSchedule(
            array_slice($this->wearTable($part, $this->later), 1),
            array_map(
                fn (int $i): float => $this->value[$i][$part] * $this->points[$i],
                range(1, $this->count - 1),
            ),
            $this->p->prices[$part],
            $this->p->promoting(),
            array_map($this->smoke(...), range(1, $this->count - 1)),
            $this->terminal($part),
            dear: array_slice($this->dear, 1),
        );
    }

    /**
     * What each level is worth to a team that starts next season with it, against starting it at level 1: wear is
     * wiped when a season ends and the levels stay.
     *
     * @return array<int, float>
     */
    private function terminal(string $part): array
    {
        if (!$this->p->levelsLast) {
            return [];
        }

        return $this->terminals[$part . '|' . $this->rate] ??= (function () use ($part): array {
            $wear = [];
            for ($level = 1; $level <= PartPrices::MAX_LEVEL; $level++) {
                $wear[$level] = self::tenths(
                    $this->wear->raceWear($this->averageBase[$part], $level, $this->p->driverFactor, 0),
                );
            }
            $season = new PartSchedule(
                array_fill(0, self::SEASON, $wear),
                array_fill(0, self::SEASON, $this->averageValue[$part] * $this->rate * $this->perPha),
                $this->p->prices[$part],
                $this->p->promoting(),
                array_fill(0, self::SEASON, null),
                [],
            );
            $worth = [];
            for ($level = 1; $level <= PartPrices::MAX_LEVEL; $level++) {
                $worth[$level] = $season->score(0, $level, 0) - $season->score(0, 1, 0);
            }

            return $worth;
        })();
    }

    /** @return (Closure(int, int): ?int)|null */
    private function smoke(int $race): ?Closure
    {
        $at = $this->p->races[$race];
        if ($at['laps'] <= 0 || $at['pace'] <= 0 || $at['seconds_per_place'] <= 0 || $this->p->racePrize <= 0) {
            return null;
        }
        $lost = $this->lost[$race];
        $stuck = $this->p->locked && $race === 0;

        return function (int $start, int $wear) use ($at, $lost, $stuck): ?int {
            $price = $this->smokePrice($at, $start, $wear, $stuck);

            return $price === null ? null : (int) round($price * $lost);
        };
    }

    /**
     * The prize money running a part to 100 % is expected to cost: places lost to the smoke, and the break when one
     * may come.
     * Null when it would likely break, unless it is stuck on the car.
     *
     * @param Race $race
     */
    private function smokePrice(array $race, int $start, int $wear, bool $stuck = true): ?int
    {
        $risk = SmokeRisk::for($start / 10, $wear / 10, $race['laps']);
        if ($risk === null) {
            return 0;
        }

        return $risk->likelyBreak() && !$stuck ? null : SmokeCost::price(
            $risk,
            $race['pace'],
            $race['seconds_per_place'],
            $this->perPlace,
            $this->p->racePrize,
        )['total'];
    }

    /**
     * Race wear in tenths by race, then level.
     *
     * @return list<array<int, int>>
     */
    private function wearTable(string $part, int $ctr): array
    {
        return $this->wears[$part . '|' . $ctr] ??= array_map(function (array $base) use ($part, $ctr): array {
            $row = [];
            for ($level = 1; $level <= PartPrices::MAX_LEVEL; $level++) {
                $row[$level] = self::tenths(
                    $this->wear->raceWear($base[$part], $level, $this->p->driverFactor, $ctr),
                );
            }

            return $row;
        }, $this->base);
    }

    private function start(string $part): int
    {
        return min(PartSchedule::WORN_OUT, self::tenths((float) $this->p->parts[$part]['start']));
    }

    private static function tenths(float $wear): int
    {
        return (int) round($wear * 10);
    }

    /**
     * @param list<Race> $races
     * @return array<string, float>
     */
    private function averageBase(array $races): array
    {
        $known = array_filter(array_column($races, 'base'));
        $average = [];
        foreach (array_keys($this->p->parts) as $part) {
            $wear = array_column($known, $part);
            $average[$part] = $wear === [] ? 0.0 : array_sum($wear) / count($wear);
        }

        return $average;
    }

    /**
     * PHA one level of each part adds at a track, weighted by what the track asks; a third each when unknown.
     *
     * @param ?array{power: int|float, handling: int|float, acceleration: int|float} $demand
     * @return array<string, float>
     */
    private function levelValue(?array $demand): array
    {
        $total = $demand === null ? 0 : array_sum($demand);
        $value = [];
        foreach (array_keys($this->p->parts) as $part) {
            $sum = 0.0;
            foreach ($this->contribution[$part] ?? [] as $attribute => $points) {
                $sum += $points * ($demand !== null && $total > 0 ? $demand[$attribute] / $total : 1 / 3);
            }
            $value[$part] = $sum;
        }

        return $value;
    }
}
