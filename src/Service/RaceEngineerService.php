<?php

declare(strict_types=1);

namespace App\Service;

use App\Engineer\CashOutlook;
use App\Engineer\BoostPlanner;
use App\Engineer\CtrCeiling;
use App\Engineer\Course;
use App\Engineer\CtrPace;
use App\Engineer\DriverHiringAdvisor;
use App\Engineer\EnergyModel;
use App\Engineer\EngineerInputs;
use App\Engineer\GroupStanding;
use App\Engineer\Money;
use App\Engineer\PartPrices;
use App\Engineer\PlaceGap;
use App\Engineer\PlanLines;
use App\Engineer\PrizeTable;
use App\Engineer\RacedCars;
use App\Engineer\RaceEngineer;
use App\Engineer\RiskCurve;
use App\Engineer\SeasonObjective;
use App\Engineer\SeasonPlan;
use App\Engineer\SeasonStart;
use App\Engineer\SmokeCost;
use App\Engineer\SmokeRisk;
use App\Engineer\TestingGate;
use App\Engineer\TyreSupplierAdvisor;
use App\Engineer\WeekendAdvice;
use App\Engineer\WeekendProblem;
use App\Engineer\WeekendSolver;
use App\Repository\EconomyLedgerRepository;
use App\Repository\RaceHistoryRepository;
use App\Repository\RaceTelemetryRepository;
use App\Repository\SeasonBudgetRepository;
use App\Repository\SeasonObjectiveRepository;
use App\Repository\StandingsRepository;
use App\Repository\TrackRepository;
use App\Repository\WeekendChoiceRepository;
use App\Repository\WeekendStateRepository;
use App\Support\OfficeFlags;
use App\Support\TrackName;

/**
 * Admin-only race engineer: loads the stored season history, reuses the values
 * Cockpit already computed and the existing advisors, and hands the pure
 * engineer classes everything they need.
 *
 * @phpstan-import-type InForce from SeasonObjective
 * @phpstan-import-type Line from RaceEngineer
 * @phpstan-import-type Plan from SeasonPlan
 * @phpstan-import-type Outlook from CashOutlook
 * @phpstan-import-type OptionRow from PlanLines
 * @phpstan-import-type Demand from WeekendProblem
 * @phpstan-import-type Race from WeekendProblem
 * @phpstan-type Round array{race: int, track_name: ?string, base: ?array<string, float>}
 * @phpstan-type Choices array{testing?: string, training?: string, staff?: string, smoke?: string}
 * @phpstan-type Weekend array{advice: WeekendAdvice, driver: ?Course, staff: ?Course}
 * @phpstan-import-type Risk from EngineerInputs
 * @phpstan-import-type BoostAdvice from EngineerInputs
 * @phpstan-import-type TestingTarget from EngineerInputs
 * @phpstan-import-type WearAdvice from EngineerInputs
 * @phpstan-import-type SmokeQuote from EngineerInputs
 * @phpstan-import-type TyreAdvice from TyreSupplierAdvisor
 * @phpstan-import-type TyreVerdict from TyreSupplierAdvisor
 * @phpstan-type TyrePanel array{
 *     pick: string,
 *     cost: int,
 *     best: string,
 *     reason: 'best'|'band'|'budget_short',
 *     wet_edge: bool,
 *     talent: ?int,
 *     baseline: ?int,
 *     finances_known: bool,
 *     figure: string,
 *     rows: list<array{
 *         name: string,
 *         cost: int,
 *         season_cost: int,
 *         total: float,
 *         parts: array{performance: float, temperature: float, durability: float, warmup: float},
 *         verdict: TyreVerdict,
 *         per_race: string,
 *         season: string
 *     }>
 * }
 * @phpstan-import-type DriverAdvice from DriverHiringAdvisor
 * @phpstan-import-type Current from DriverHiringAdvisor
 * @phpstan-import-type HiringMoney from DriverHiringAdvisor
 * @phpstan-type DriverPanel array{
 *     verdict: string,
 *     reason: string,
 *     answer: string,
 *     figure: ?string,
 *     current: ?array{name: string, rating: ?string, overall: string, cap: ?int, age: int, salary: string,
 *         races_left: int},
 *     group_average: ?string,
 *     extension: ?array{fee: string, salary: string, exact: bool},
 *     shortlist: list<array{
 *         name: string,
 *         rating: string,
 *         gain: ?string,
 *         salary: string,
 *         to_sign: string,
 *         age: int,
 *         overall: int,
 *         favourites: int,
 *         fits: string
 *     }>,
 *     out: list<array{label: string, count: int}>,
 *     notes: list<string>
 * }
 * @phpstan-type DriverCall array{advice: DriverAdvice, line: Line, panel: DriverPanel}
 * @phpstan-type EnergyCap array{cap: int, estimate: bool, start: ?int}
 * @phpstan-type Context array{
 *     user: int,
 *     season: int,
 *     raceNb: int,
 *     cash: int,
 *     weekends: list<array<string, mixed>>,
 *     ledger: list<array<string, mixed>>,
 *     outlook_ledger: list<array<string, mixed>>,
 *     outlook: Outlook,
 *     usual_ctr: float,
 *     earned: list<array<string, mixed>>,
 *     run: list<array<string, mixed>>,
 *     objectives: array<int, string>,
 *     every_race: bool,
 *     objective: InForce
 * }
 */
class RaceEngineerService
{
    private const array PINNABLE = [SeasonObjective::PROMOTE, SeasonObjective::STAY];
    private const string AUTO = 'auto';
    private const array TYRE_DIVISIONS = ['Pro', 'Master', 'Elite'];
    private const array TYRE_WEAR_SCALE = ['Very Low' => 1, 'Low' => 2, 'Medium' => 3, 'High' => 4, 'Very High' => 5];
    /** GPRO's bonus for taking part in every race of the season. */
    private const int FULL_SEASON_BONUS = 5_000_000;
    private const int SESSION_LAPS = 100;
    /** Signing longer than this is not on offer, so a driver's course is never counted past it. */
    private const int LONGEST_CONTRACT = 17;
    private const string OFFER_NOTE = 'Offer a 17-race contract. Each offer costs from $500,000 and is not refunded; '
        . 'drivers decide Mondays and Thursdays, 19:00–21:00 CET.';
    /** Why market drivers were left out, in the order the panel lists them. */
    private const array OUT_LABELS = [
        'retiring' => 'Retiring',
        'cap' => 'Over the cap',
        'age' => 'Aged 35 or more',
        'offers' => 'Has offers',
        'salary_average' => "Above your group's average",
        'salary_plan' => 'Salary over the plan',
        'switch_cost' => 'Switch cost over the plan',
    ];

    public function __construct(
        private readonly SeasonObjectiveRepository $pins,
        private readonly StandingsRepository $standings,
        private readonly WeekendStateRepository $weekends,
        private readonly EconomyLedgerRepository $ledger,
        private readonly TrackRepository $tracks,
        private readonly CarWearService $wear,
        private readonly CarWearPlannerService $planner,
        private readonly WeekendPlanner $weekendPlanner,
        private readonly RaceHistoryRepository $history,
        private readonly SeasonBudgetRepository $budgets,
        private readonly CtrCeiling $ceiling,
        private readonly RiskAdvisorService $riskAdvisor,
        private readonly BoostFuelService $boost,
        private readonly BoostPlanner $boostPlanner,
        private readonly FuelModel $fuel,
        private readonly RaceTelemetryRepository $telemetry,
        private readonly IdealPilotService $idealPilot,
        private readonly CtrModelService $ctrModel,
        private readonly float $ctrGainFraction,
        private readonly ?WeekendChoiceRepository $choices = null,
        private readonly WearAdvisorService $wearAdvisor = new WearAdvisorService(),
        private readonly ?RecruitmentService $recruitment = null,
        private readonly ?RiskCurveService $riskCurves = null,
    ) {
    }

    /**
     * @param array<string, mixed> $c Cockpit's already-computed values
     * @param bool $stale A race has finished since the last sync: the figures are last weekend's, so the
     *                    engineer asks for a re-sync instead of planning (or saving a plan) on them.
     * @return array{
     *     objective: InForce,
     *     lines: list<Line>,
     *     season: int,
     *     tyres: ?TyrePanel,
     *     car_updated: bool,
     *     driver: ?DriverPanel,
     *     options: list<OptionRow>
     * }
     */
    public function forCockpit(int $userId, array $c, bool $stale = false): array
    {
        $ctx = $this->context($userId, $c);
        $objective = $ctx['objective'];
        $season = $ctx['season'];
        $locked = OfficeFlags::done(self::arr($c['office'] ?? null), 'doneCarRepair');

        if ($stale) {
            return [
                'objective' => $objective,
                'lines' => [RaceEngineer::stale()],
                'season' => $season,
                'tyres' => null,
                'car_updated' => $locked,
                'driver' => null,
                'options' => [],
            ];
        }

        $choices = $this->choicesFor($userId, $season, $ctx['raceNb']);
        $rounds = $this->rounds($c);
        $energy = $this->energyCap($ctx, $rounds, $c);
        ['weekend' => $weekend, 'plan' => $plan, 'tyres' => $tyres]
            = $this->plannedSeason($ctx, $c, $rounds, $energy['cap'], $locked, $choices);
        if ($plan !== null) {
            try {
                $this->budgets->save($userId, $season, $ctx['raceNb'], $plan);
            } catch (\Throwable $e) {
                // Saving only feeds the Season screen; the advice stands without it.
                error_log('[Engineer] ' . $e::class);
            }
        } elseif (($choices['testing'] ?? null) !== 'do' && self::hasTestingWear($c)) {
            // Without a plan the engineer advises no test, so its wear is not on the car.
            $c = $this->withoutTestingWear($c);
        }

        $inputs = $this->inputs($ctx, $rounds, $weekend, $plan, $c, $locked, $energy, $choices);
        if ($weekend === null) {
            $inputs = $inputs->withSmoke($this->smokeQuotes($ctx, $inputs, $c));
        }

        $driver = $objective['over']
            ? null
            : $this->driverCall($c, $inputs, $ctx['cash'], $objective['objective'] === SeasonObjective::PROMOTE);
        $inputs = $inputs->withBoost($this->boostAdvice($ctx, $inputs, $c));
        $lines = RaceEngineer::brief($inputs->withTyreAdvice($tyres)->withDriverAdvice($driver['advice'] ?? null));

        return [
            'objective' => $objective,
            'lines' => $lines,
            'season' => $season,
            'tyres' => $tyres === null ? null : self::tyrePanel($tyres),
            'car_updated' => $locked,
            'driver' => $driver['panel'] ?? null,
            'options' => $weekend === null || $objective['over'] ? [] : PlanLines::options($weekend['advice']),
        ];
    }

    /**
     * The Driver panel for a manager with no driver under contract, whose screen has no card to plan: who to
     * sign, checked against the cash only. Null when the advice cannot be built.
     *
     * @param array<string, mixed> $c Cockpit's already-computed values
     * @return ?array{line: Line, panel: DriverPanel}
     */
    public function driverCard(int $userId, array $c): ?array
    {
        if ($this->recruitment === null) {
            return null;
        }

        try {
            $ctx = $this->context($userId, $c);
            // The division, the cap and the ages may still be last season's.
            if ($ctx['objective']['over']) {
                return null;
            }
            $cash = $ctx['cash'];
            $promote = $ctx['objective']['objective'] === SeasonObjective::PROMOTE;
        } catch (\Throwable $e) {
            // Without the stored season the shortlist still stands on the cash guard.
            error_log('[Engineer] ' . $e::class);
            $cash = self::cash($c);
            $promote = false;
        }
        $driver = $this->driverCall($c, null, $cash, $promote);

        return $driver === null ? null : ['line' => $driver['line'], 'panel' => $driver['panel']];
    }

    /**
     * The weekend solved with the season's tyres paid for, and what the season then looks like.
     *
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @param list<Round> $rounds
     * @param Choices $choices
     * @return array{weekend: ?Weekend, plan: ?Plan, tyres: ?TyreAdvice}
     */
    private function plannedSeason(
        array $ctx,
        array $c,
        array $rounds,
        int $energyCap,
        bool $locked,
        array $choices,
    ): array {
        $weekend = $this->plannedWeekend($ctx, $c, $rounds, $energyCap, $locked, $choices);
        $plan = $weekend === null ? null : SeasonPlan::from($weekend['advice'], $ctx['objectives']);
        $tyres = $this->tyreAdvice($c, $plan, $ctx);
        $tyreExtra = self::tyrePickExtra($tyres, $ctx['outlook_ledger']);
        if ($weekend !== null && $tyreExtra !== 0) {
            // The contract is signed before anything the rest of the season buys.
            $signed = ['committed' => (int) $ctx['outlook']['committed'] + $tyreExtra] + $ctx['outlook'];
            $signedCtx = ['outlook' => $signed] + $ctx;
            $weekend = $this->plannedWeekend($signedCtx, $c, $rounds, $energyCap, $locked, $choices);
            $plan = $weekend === null ? null : SeasonPlan::from($weekend['advice'], $ctx['objectives']);
        }

        return ['weekend' => $weekend, 'plan' => $plan, 'tyres' => $tyres];
    }

    /**
     * The weekend solved, or null when it can't be: a failure leaves the card its plan-less advice.
     *
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @param list<Round> $rounds
     * @param Choices $choices
     * @return ?Weekend
     */
    private function plannedWeekend(
        array $ctx,
        array $c,
        array $rounds,
        int $energyCap,
        bool $locked,
        array $choices,
    ): ?array {
        try {
            return $this->weekend($ctx, $c, $rounds, $energyCap, $locked, $choices);
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);

            return null;
        }
    }

    /**
     * The weekend solved with its courses. A course is first weighed at what a place pays; the solved season may value
     * one differently, and money may not stretch to a course, so the weekend is solved again when that changes which
     * courses go. Null while the season can't be planned: costs, calendar or the next race's wear unknown.
     *
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @param list<Round> $rounds
     * @param Choices $choices
     * @return ?Weekend
     */
    private function weekend(
        array $ctx,
        array $c,
        array $rounds,
        int $energyCap,
        bool $locked,
        array $choices,
    ): ?array {
        $problem = $this->problem($ctx, $c, $rounds, $energyCap, $locked, $choices);
        if ($problem === null) {
            return null;
        }

        $spend = static fn (?Course ...$courses): int => array_sum(array_map(
            static fn (?Course $course): int => $course !== null && $course->goes() ? $course->cost : 0,
            $courses,
        ));
        [$driver, $staff] = $this->courses($c, $problem, PrizeTable::perPlace($problem->division), $choices);
        $advice = $this->weekendPlanner->advise($problem->spending($spend($driver, $staff)));

        [$driver, $staff] = $this->courses($c, $problem, $advice->plan()['place'], $choices);
        if ($spend($driver, $staff) !== $advice->problem->spend) {
            $advice = $this->weekendPlanner->advise($problem->spending($spend($driver, $staff)));
        }
        if ($advice->plan()['headroom'] < 0 && $advice->problem->spend > 0) {
            [$driver, $staff] = [$driver?->unaffordable(), $staff?->unaffordable()];
            if ($spend($driver, $staff) !== $advice->problem->spend) {
                $advice = $this->weekendPlanner->advise($problem->spending($spend($driver, $staff)));
            }
        }

        return ['advice' => $advice, 'driver' => $driver, 'staff' => $staff];
    }

    /**
     * The driver and staff courses still open this weekend, at what a place is worth to the plan.
     *
     * @param array<string, mixed> $c
     * @param Choices $choices
     * @return array{?Course, ?Course}
     */
    private function courses(array $c, WeekendProblem $problem, float $perPlace, array $choices): array
    {
        $office = self::arr($c['office'] ?? null);
        $contract = $office['driRacesLeft'] ?? null;
        $races = is_numeric($contract) && (int) $contract > 0 ? (int) $contract : count($problem->races);
        /** @var list<array{name: string, score: float, cost: int, gains: array<string, float>}> $courses */
        $courses = self::list($c['training_courses'] ?? $c['training_picks'] ?? null);

        return [
            OfficeFlags::done($office, 'doneDriTrain') ? null : Course::driver(
                $courses,
                $problem->division,
                min($races, self::LONGEST_CONTRACT),
                $perPlace,
                $choices['training'] ?? null,
            ),
            OfficeFlags::done($office, 'doneStaffTrain') ? null : Course::staff(
                self::list($c['staff_courses'] ?? null),
                $perPlace,
                $choices['staff'] ?? null,
            ),
        ];
    }

    /**
     * Everything the weekend is solved from. Null unless the season can be planned: division, costs and parts known,
     * a race left, the calendar's first remaining round being the next race, and its track wear known for every part.
     *
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @param list<Round> $rounds
     * @param Choices $choices
     */
    private function problem(
        array $ctx,
        array $c,
        array $rounds,
        int $energyCap,
        bool $locked,
        array $choices,
    ): ?WeekendProblem {
        $outlook = $ctx['outlook'];
        $raceNb = $ctx['raceNb'];
        $parts = $this->wearParts($c);
        $division = self::stringOrNull($c['division'] ?? null);
        if (
            $division === null || !$outlook['known'] || $parts === null
            || $raceNb < 1 || $raceNb > SeasonObjective::RACES
        ) {
            return null;
        }

        $season = $this->races($ctx['season'], $rounds, $this->demands($c), $division);
        $left = array_values(array_filter($season, static fn (array $race): bool => $race['race'] >= $raceNb));
        // The first round must be the next race itself: a calendar gap would price the wrong track.
        if (
            ($left[0]['race'] ?? null) !== $raceNb
            || $left[0]['base'] === null
            || array_diff_key($parts, $left[0]['base']) !== []
        ) {
            return null;
        }

        $now = [];
        $prices = [];
        foreach ($parts as $part => $row) {
            $now[$part] = ['level' => $row['level'], 'start' => $row['start']];
            $prices[$part] = PartPrices::for($part, $this->planner->listedPrices(self::arr($c['car'] ?? null), $part));
        }
        $numbers = $ctx['objective']['numbers'];
        $tested = OfficeFlags::done(self::arr($c['office'] ?? null), 'doneTesting');
        $asked = max(0, (int) ($c['training_laps'] ?? 0));
        $testing = $choices['testing'] ?? null;

        return new WeekendProblem(
            objective: $ctx['objective']['objective'] ?? SeasonObjective::STAY,
            division: $division,
            races: $left,
            season: $season,
            parts: $now,
            prices: $prices,
            driverFactor: $this->wear->driverFactor(self::arr($c['driver'] ?? null)),
            cash: $ctx['cash'],
            committed: (int) $outlook['committed'],
            income: (int) $outlook['income'],
            habit: (int) $outlook['training'],
            spend: 0,
            seasonStart: SeasonStart::cash($ctx['ledger'], $ctx['weekends']),
            locked: $locked,
            energyCap: max(0, min(EnergyModel::HARD_MAX, $energyCap)),
            usualCtr: $ctx['usual_ctr'],
            raced: RacedCars::from(
                $now,
                $ctx['earned'],
                $ctx['run'],
                $this->history->forSeason($ctx['user'], $ctx['season'] - 1),
                self::heldFrom($ctx['objectives'], $raceNb),
            ),
            racePrize: PrizeTable::at($division, $numbers['projected_pos'] ?? $numbers['pos'] ?? 0)
                * (int) (($numbers['projected_pos'] ?? $numbers['pos']) !== null),
            session: $this->session($c, $division, $tested, $asked),
            // Laps set on the Cockpit after a session has run are the manager's own extra ones.
            testing: $tested && $testing !== 'skip' ? 'do' : $testing,
            smoking: $choices['smoke'] ?? null,
            raised: SeasonObjective::nearRelegation($numbers['projected_pos'], $numbers['relegation_pos']),
            levelsLast: $division !== 'Rookie',
            bonus: $ctx['every_race'] ? self::FULL_SEASON_BONUS : 0,
        );
    }

    /**
     * The testing session on offer: the laps set on the Cockpit, or all GPRO still allows. Null when none can run,
     * and once one has run unless the manager set more laps.
     *
     * @param array<string, mixed> $c
     * @return ?array{rates: array<string, float>, laps: int, asked: bool, cost: int}
     */
    private function session(array $c, string $division, bool $tested, int $asked): ?array
    {
        $track = self::stringOrNull($c['testing_track'] ?? null);
        $left = self::intOrNull($c['testing_laps_left'] ?? null) ?? self::SESSION_LAPS;
        $laps = min($left, $asked > 0 ? $asked : self::SESSION_LAPS);
        if (
            $track === null
            || !(bool) ($c['testing_open'] ?? false)
            || self::list($c['testing_targets'] ?? null) === []
            || $division === 'Rookie'
            || $laps <= 0
            || ($tested && $asked === 0)
        ) {
            return null;
        }

        $wear = $this->wear->testingWearRates(
            ['id' => 0, 'name' => $track],
            self::arr($c['car'] ?? null),
            self::arr($c['driver'] ?? null),
        );
        if (!isset($wear['parts'])) {
            return null;
        }

        return [
            'rates' => array_map(static fn (array $part): float => (float) $part['per_lap'], $wear['parts']),
            'laps' => $laps,
            'asked' => $asked > 0,
            // GPRO charges a session once a race, however many stints it is run in.
            'cost' => $tested ? 0 : WeekendSolver::SESSION_COST,
        ];
    }

    /**
     * The calendar's races with what each track asks of the car and what a point of Clear Track Risk buys there.
     *
     * @param list<Round> $rounds
     * @param array<int, ?Demand> $demands
     * @return list<Race>
     */
    private function races(int $season, array $rounds, array $demands, string $division): array
    {
        $gap = $this->placeGap($season);

        return array_map(function (array $round) use ($gap, $demands, $division): array {
            $track = $round['track_name'] === null ? null : $this->tracks->findByName($round['track_name']);
            $laps = (int) ($track['laps'] ?? 0);

            return $round + [
                'demand' => $demands[$round['race']] ?? null,
                'laps' => $laps,
                'pace' => $track === null ? 0.0 : CtrPace::secondsPerPointPerLap(
                    (float) ($track['lap_length'] ?? 0.0),
                    (float) ($track['avg_speed'] ?? 0.0),
                    $this->ctrGainFraction,
                ),
                'seconds_per_place' => $gap->secondsPerPlace($division, $laps),
            ];
        }, $rounds);
    }

    /**
     * What the Engineer's plan does with each part at the Cockpit's own risk and laps, for its swap card. Of the
     * plan's ways to run the weekend it reads the one the slider asks for, with a test or without, and nothing smoking:
     * the card is about what to fit. Null when the season can't be planned.
     *
     * @param array<string, mixed> $c Cockpit's already-computed values
     * @return ?array{picks: array<string, array{level: int, kind: string, cost: int}>, why: string}
     */
    public function swapPicks(int $userId, array $c): ?array
    {
        $ctx = $this->context($userId, $c);
        $rounds = $this->rounds($c);
        $energy = $this->energyCap($ctx, $rounds, $c);
        $choices = $this->choicesFor($userId, $ctx['season'], $ctx['raceNb']);
        $weekend = $this->plannedSeason($ctx, $c, $rounds, $energy['cap'], false, $choices)['weekend'];
        if ($weekend === null) {
            return null;
        }

        $testing = self::floats($c['training_wear'] ?? null);
        $options = $weekend['advice']->options;
        $plan = $options[WeekendSolver::best($options, array_sum($testing) > 0 ? 'do' : 'skip', 'skip')];
        $solver = $this->weekendPlanner->reopen($weekend['advice'], $plan);
        $picks = [];
        foreach (array_keys($weekend['advice']->problem->parts) as $part) {
            $step = $solver->swapAt($plan, $part, (int) ($c['ctr'] ?? 0), $testing[$part] ?? 0.0);
            if ($step['kind'] !== 'keep') {
                $picks[$part] = ['level' => $step['level'], 'kind' => $step['kind'], 'cost' => $step['cost']];
            }
        }

        return [
            'picks' => $picks,
            'why' => $weekend['advice']->problem->promoting()
                ? 'Most places the season can pay for'
                : 'Keeps the car as strong over the season for the least money',
        ];
    }

    /**
     * @param array<string, mixed> $c
     */
    private static function hasTestingWear(array $c): bool
    {
        foreach (self::arr(self::arr($c['wear'] ?? null)['parts'] ?? null) as $part) {
            $training = self::arr($part)['training'] ?? null;
            if (is_numeric($training) && (float) $training > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * $c as the Cockpit would compute it with no testing laps: each part's testing wear taken out of its
     * projection, and the forced swaps classified again from that. The Cockpit's swap plan priced the old forced
     * set, so it goes when that set changes.
     *
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    private function withoutTestingWear(array $c): array
    {
        $wear = self::arr($c['wear'] ?? null);
        $parts = [];
        $classify = [];
        foreach (self::arr($wear['parts'] ?? null) as $label => $part) {
            $part = self::arr($part);
            $training = is_numeric($part['training'] ?? null) ? (float) $part['training'] : 0.0;
            $part = [
                'training' => 0.0,
                'est' => round((float) ($part['est'] ?? 0) - $training, 1),
                'end' => round((float) ($part['end'] ?? 0) - $training, 1),
            ] + $part;
            $parts[$label] = $part;
            $classify[$label] = [
                'level' => (int) ($part['level'] ?? 0),
                'start' => (float) ($part['start'] ?? 0),
                'est' => $part['est'],
                'end' => $part['end'],
            ];
        }
        $advice = $this->wearAdvisor->classify($classify);
        $wasForced = array_column(self::list(self::arr($c['wear_advice'] ?? null)['swap'] ?? null), 'part');

        return [
            'wear' => ['parts' => $parts] + $wear,
            'training_wear' => [],
            'wear_advice' => $advice,
            'training_laps' => 0,
            'swap_plan' => array_column($advice['swap'], 'part') === $wasForced ? $c['swap_plan'] ?? null : null,
        ] + $c;
    }

    public function pin(int $userId, int $season, string $value): bool
    {
        if ($value === self::AUTO) {
            $this->pins->clear($userId, $season);

            return true;
        }
        $objective = SeasonObjective::normalise($value);
        if (!in_array($objective, self::PINNABLE, true)) {
            return false;
        }

        $this->pins->save($userId, $season, $objective);

        return true;
    }

    public function choose(int $userId, int $season, int $race, string $item, string $choice): bool
    {
        if (
            $this->choices === null
            || !in_array($item, WeekendChoiceRepository::ITEMS, true)
            || !in_array($choice, ['do', 'skip', 'clear'], true)
            || $season < 1
            || $race < 1
            || $race > SeasonObjective::RACES
        ) {
            return false;
        }

        if ($choice === 'clear') {
            $this->choices->clear($userId, $season, $race, $item);
        } else {
            $this->choices->save($userId, $season, $race, $item, $choice);
        }

        return true;
    }

    /**
     * @return Choices
     */
    public function choicesFor(int $userId, int $season, int $race): array
    {
        return $this->choices?->choices($userId, $season, $race) ?? [];
    }

    /**
     * What the engineer knows before it plans: the race, the cash, the stored season and the objective in force.
     *
     * @param array<string, mixed> $c
     * @return Context
     */
    private function context(int $userId, array $c): array
    {
        $office = self::arr($c['office'] ?? null);
        $menu = self::arr($c['menu'] ?? null);
        $season = (int) ($office['seasonNb'] ?? 0);
        $raceNb = (int) ($office['raceNb'] ?? 0);
        $cash = self::cash($c);

        $standingsRow = $this->standingsRow($userId, $season, $raceNb);
        $weekends = $this->weekends->forSeason($userId, $season);
        $seasonLedger = $this->ledger->forSeason($userId, $season);

        $racesRun = $standingsRow === null ? max(0, $raceNb - 1) : max(0, (int) $standingsRow['race'] - 1);
        // Before race 1 there is nothing for this season yet; last season's final race is the best estimate.
        $outlookLedger = $seasonLedger;
        $outlookWeekends = $weekends;
        if ($seasonLedger === []) {
            $outlookLedger = $this->ledger->forSeason($userId, $season - 1);
            if ($weekends === []) {
                $outlookWeekends = $this->weekends->forSeason($userId, $season - 1);
            }
        }
        $run = $this->history->forSeason($userId, $season);
        // The Clear Track Risk the income was earned at: a different one earns more or less.
        $earned = $seasonLedger === [] ? $this->history->forSeason($userId, $season - 1) : $run;
        $risks = array_filter(array_column($earned, 'clear_dry_risk'), is_numeric(...));
        $racesLeft = max(0, SeasonObjective::RACES - $racesRun);
        $outlook = self::atSignedTyreCost(
            CashOutlook::from(
                $outlookWeekends === [] ? null : $outlookWeekends[array_key_last($outlookWeekends)],
                $outlookLedger,
                $cash,
                $racesLeft,
            ),
            self::signedTyreCost($c),
            $outlookLedger,
            $racesLeft,
        );

        $proposal = SeasonObjective::propose(
            $standingsRow,
            $raceNb,
            $outlook,
            $cash,
            GroupStanding::car(self::arr($c['money_levels'] ?? null), $menu)['rank'] ?? null,
            ($c['division'] ?? null) === 'Elite',
            ($c['division'] ?? null) === 'Rookie',
        );
        $objective = SeasonObjective::inForce($proposal, $this->pins->find($userId, $season));
        $objectives = [];
        foreach (self::arr($this->budgets->find($userId, $season)['plan']['objectives'] ?? null) as $race => $kept) {
            if (is_string($kept)) {
                $objectives[(int) $race] = $kept;
            }
        }
        $objectives[$raceNb] = $objective['objective'] ?? SeasonObjective::STAY;

        return [
            'user' => $userId,
            'season' => $season,
            'raceNb' => $raceNb,
            'cash' => $cash,
            'weekends' => $weekends,
            'ledger' => $seasonLedger,
            'outlook_ledger' => $outlookLedger,
            'outlook' => $outlook,
            'usual_ctr' => $risks === [] ? 0.0 : array_sum($risks) / count($risks),
            'earned' => $earned,
            'run' => $run,
            'objectives' => $objectives,
            'every_race' => count($run) >= $raceNb - 1,
            'objective' => $objective,
        ];
    }

    /**
     * The race Stay has held the car from: the one after the last that was run to be promoted.
     *
     * @param array<int, string> $objectives
     */
    private static function heldFrom(array $objectives, int $raceNb): int
    {
        for ($race = $raceNb - 1; $race >= 1; $race--) {
            if (($objectives[$race] ?? null) === SeasonObjective::PROMOTE) {
                return $race + 1;
            }
        }

        return 1;
    }

    /**
     * @param array<string, mixed> $c
     */
    private static function cash(array $c): int
    {
        // Every sync fetches the office; the menu only once a season.
        return (int) (self::arr($c['office'] ?? null)['cash'] ?? self::arr($c['menu'] ?? null)['cash'] ?? 0);
    }

    /**
     * What the signed supplier charges a race, from the feed. Null when unsigned, or the feed doesn't carry
     * the supplier with a price.
     *
     * @param array<string, mixed> $c
     */
    private static function signedTyreCost(array $c): ?int
    {
        $signed = self::arr($c['office'] ?? null)['tyreSupplierId'] ?? null;
        if (!is_numeric($signed) || (int) $signed === 0) {
            return null;
        }
        foreach (self::list(self::arr($c['tyre_suppliers'] ?? null)['suppliers'] ?? null) as $supplier) {
            $id = $supplier['id'] ?? null;
            $cost = $supplier['cost'] ?? null;
            if (is_numeric($id) && (int) $id === (int) $signed) {
                return is_numeric($cost) && (int) $cost > 0 ? (int) $cost : null;
            }
        }

        return null;
    }

    /**
     * The outlook with every race's tyre line at the signed price. Before race 1 the ledger still carries
     * last season's supplier, and the contract is paid from the first race on.
     *
     * @param Outlook $outlook
     * @param list<array<string, mixed>> $ledger
     * @return Outlook
     */
    private static function atSignedTyreCost(array $outlook, ?int $cost, array $ledger, int $racesLeft): array
    {
        if ($cost === null || !$outlook['known']) {
            return $outlook;
        }
        $extra = $cost - CashOutlook::latestTyreCost($ledger);

        return [
            'known' => true,
            'committed' => (int) $outlook['committed'] + $extra,
            'income' => $outlook['income'],
            'free_cash' => (int) $outlook['free_cash'] - $extra * $racesLeft,
            'end_committed' => (int) $outlook['end_committed'] - $extra * $racesLeft,
            'training' => $outlook['training'],
        ];
    }

    /**
     * @param Context $ctx
     * @param list<Round> $rounds
     * @param ?Weekend $weekend
     * @param ?Plan $plan
     * @param array<string, mixed> $c
     * @param bool $carLocked This race's car update is spent: nothing can be swapped before the race.
     * @param EnergyCap $energy
     * @param Choices $choices
     */
    private function inputs(
        array $ctx,
        array $rounds,
        ?array $weekend,
        ?array $plan,
        array $c,
        bool $carLocked,
        array $energy,
        array $choices,
    ): EngineerInputs {
        ['objective' => $objective, 'season' => $season, 'raceNb' => $raceNb] = $ctx;
        $parts = $this->wearParts($c);
        /** @var ?WearAdvice $wearAdvice */
        $wearAdvice = self::arrOrNull($c['wear_advice'] ?? null);
        $driver = self::arr($c['driver'] ?? null);
        $driverFactor = $this->wear->driverFactor($driver);
        $forced = array_column($wearAdvice['swap'] ?? [], 'part');
        $weather = self::arrOrNull($c['weather'] ?? null);
        $stale = (bool) ($c['setup_stale'] ?? false);
        $trackName = (string) ($c['track_name'] ?? '');
        $track = $trackName === '' ? null : $this->tracks->findByName($trackName);
        $office = self::arr($c['office'] ?? null);

        $ceiling = $parts === null
            ? null
            : $this->ceiling->for($parts, $driverFactor, WearAdvisorService::THRESHOLD_SWAP, $carLocked);
        $stuckSmoke = $carLocked && $parts !== null
            ? $this->ceiling->pastLimitAtZero($parts, $driverFactor, WearAdvisorService::THRESHOLD_SWAP)
            : [];
        $testingTrack = $c['testing_track'] ?? null;
        $car = self::arr($c['car'] ?? null);

        $targets = self::list($c['testing_targets'] ?? null);
        $picks = self::list($c['training_picks'] ?? null);

        /** @var ?array{name: string, score: float, cost: int, gains: array<string, float>} $pick */
        $pick = $picks[0] ?? null;
        /** @var ?TestingTarget $target */
        $target = $targets[0] ?? null;

        return new EngineerInputs(
            objective: $objective,
            outlook: $ctx['outlook'],
            cash: $ctx['cash'],
            currentCtr: (int) ($c['ctr'] ?? 0),
            ctrCeiling: $ceiling,
            pushAdvice: $this->pushAdvice($c, $rounds, $raceNb),
            wearAdvice: $wearAdvice,
            forcedSwapCost: $this->forcedSwapCost($forced, self::arrOrNull($c['swap_plan'] ?? null)),
            trainingPick: $pick,
            testingTarget: $target,
            testingTrack: is_string($testingTrack) && $testingTrack !== '' ? $testingTrack : null,
            testingCost: WeekendSolver::SESSION_COST,
            risk: $this->risk(
                $driver,
                $track,
                $weather,
                $stale,
                $season,
            ),
            boost: null,
            weatherStale: $stale,
            plan: $plan,
            staffStanding: GroupStanding::staff(
                self::arr($c['group_staff'] ?? null),
                self::arr($c['menu'] ?? null),
                $objective['objective'] ?? SeasonObjective::STAY,
            ),
            testingLaps: (int) ($c['training_laps'] ?? 0),
            division: self::stringOrNull($c['division'] ?? null),
            carUpdated: $carLocked,
            tested: OfficeFlags::done($office, 'doneTesting'),
            driverTrained: OfficeFlags::done($office, 'doneDriTrain'),
            stuckSmoke: $stuckSmoke,
            energyCap: $energy['cap'],
            energyEstimate: $energy['estimate'],
            energyStart: $energy['start'],
            trainingChoice: $choices['training'] ?? null,
            testingChoice: $choices['testing'] ?? null,
            testingGate: TestingGate::decide(
                (bool) ($c['testing_open'] ?? false) && $target !== null,
                self::stringOrNull($c['division'] ?? null),
                $this->carWear($c),
            ),
            season: $season,
            race: $raceNb,
            unknownTrack: $parts === null && $track === null && $trackName !== '' ? TrackName::base($trackName) : null,
            carWear: $this->carWear($c),
            weekend: $weekend['advice'] ?? null,
            course: $weekend['driver'] ?? null,
            staffCourse: $weekend['staff'] ?? null,
            staffTrained: OfficeFlags::done($office, 'doneStaffTrain'),
        );
    }

    /**
     * Which supplier to sign for the season, while GPRO's contract window is open on a Pro, Master or Elite team
     * that has not signed. Null once the season is over, when the window is shut or anything the advice reads
     * fails.
     *
     * @param array<string, mixed> $c
     * @param ?Plan $plan
     * @param Context $ctx
     * @return ?TyreAdvice
     */
    private function tyreAdvice(array $c, ?array $plan, array $ctx): ?array
    {
        $division = (string) ($c['division'] ?? '');
        $feed = self::arr($c['tyre_suppliers'] ?? null);
        $signed = self::arr($c['office'] ?? null)['tyreSupplierId'] ?? null;
        $suppliers = self::list($feed['suppliers'] ?? null);
        // The feed is cached across managers, so its own canSignContract may be someone else's: only this
        // manager's office says whether they have signed.
        if (
            $ctx['objective']['over']
            || !in_array($division, self::TYRE_DIVISIONS, true)
            || !is_numeric($signed)
            || (int) $signed !== 0
            || $suppliers === []
        ) {
            return null;
        }

        try {
            $names = array_map(
                static fn (array $row): ?string => self::stringOrNull($row['track_name'] ?? null),
                self::list($c['season_calendar'] ?? null),
            );
            $talent = self::arr($c['driver'] ?? null)['talent'] ?? null;
            $baseline = $this->idealPilot->getIdealPilot($division)['stats']['Talent'] ?? null;

            return TyreSupplierAdvisor::advise(
                $suppliers,
                $division,
                TyreSupplierAdvisor::races(
                    $names,
                    $this->telemetry->trackConditions(),
                    $this->tyreWear($names),
                ),
                is_numeric($talent) ? (int) $talent : null,
                is_numeric($baseline) ? (int) $baseline : null,
                $plan,
                CashOutlook::latestTyreCost($ctx['outlook_ledger']),
            );
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);

            return null;
        }
    }

    /**
     * What the advised pick costs a race over today's tyre line; 0 without advice checked against a plan.
     *
     * @param ?TyreAdvice $advice
     * @param list<array<string, mixed>> $ledger
     */
    private static function tyrePickExtra(?array $advice, array $ledger): int
    {
        return $advice === null || !$advice['finances_known']
            ? 0
            : $advice['cost'] - CashOutlook::latestTyreCost($ledger);
    }

    /**
     * The calendar's tracks on a numeric scale, keyed by base name. A track the database doesn't know, or whose
     * wear label isn't one we scale, is left out.
     *
     * @param list<?string> $names
     * @return array<string, float>
     */
    private function tyreWear(array $names): array
    {
        $wear = [];
        foreach ($names as $name) {
            if ($name === null) {
                continue;
            }
            $scale = self::TYRE_WEAR_SCALE[(string) ($this->tracks->findByName($name)['tyre_wear'] ?? '')] ?? null;
            if ($scale !== null) {
                $wear[TrackName::base($name)] = (float) $scale;
            }
        }

        return $wear;
    }

    /**
     * @param TyreAdvice $advice
     * @return TyrePanel
     */
    private static function tyrePanel(array $advice): array
    {
        return [
            ...$advice,
            'figure' => Money::short($advice['cost']) . ' a race',
            'rows' => array_map(static fn (array $row): array => [
                ...$row,
                'per_race' => Money::short($row['cost']),
                'season' => Money::short($row['season_cost']),
            ], $advice['rows']),
        ];
    }

    /**
     * Keep, extend, replace or hire, from the stored driver profile, the cached market and the card's plan. Null
     * without a recruitment service, or when anything the advice reads fails (a driver under contract with no
     * usable profile included).
     *
     * @param array<string, mixed> $c
     * @param ?EngineerInputs $card the card's final inputs; null on the no-driver screen, which has neither a
     *                              driver nor a plan
     * @return ?DriverCall
     */
    private function driverCall(array $c, ?EngineerInputs $card, int $cash, bool $promote): ?array
    {
        $recruitment = $this->recruitment;
        if ($recruitment === null) {
            return null;
        }

        try {
            $division = self::stringOrNull($c['division'] ?? null);
            $division = $division === '' ? null : $division;
            $office = self::arr($c['office'] ?? null);
            $driver = $card === null ? null : self::currentDriver($recruitment, $c, $division);
            ['ids' => $trackIds, 'left' => $seasonRacesLeft] = self::racesAhead($c, (int) ($office['raceNb'] ?? 0));
            $rows = self::arr($c['driver_market'] ?? null)['rows'] ?? null;
            $rows = is_array($rows) ? array_values($rows) : null;

            $advice = DriverHiringAdvisor::advise(
                $driver['current'] ?? null,
                $rows !== null && $division !== null ? self::rated($recruitment, $rows, $division) : null,
                $rows !== null,
                $trackIds,
                $division === null ? null : $recruitment->capFor($division),
                self::groupDriverSalary($c),
                $card === null ? null : self::hiringMoney($card),
                $cash,
                $promote,
                $seasonRacesLeft,
            );
            $line = RaceEngineer::driverLine($advice);

            return [
                'advice' => $advice,
                'line' => $line,
                'panel' => self::driverPanel($advice, $line, $driver['overall'] ?? null, $division),
            ];
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);

            return null;
        }
    }

    /**
     * What the season plan leaves for a driver change; null without a plan.
     *
     * @return ?HiringMoney
     */
    private static function hiringMoney(EngineerInputs $inputs): ?array
    {
        $plan = $inputs->plan;

        return $plan === null ? null : [
            'rows' => $plan['rows'],
            'cushion' => $plan['cushion'],
            'target' => $plan['target'],
            // Giving up this weekend's upgrades would pay for a driver too; what is spare without that is less.
            'envelope' => $plan['envelope'] + $plan['upgrades'],
            'spare' => $plan['envelope'],
        ];
    }

    /**
     * The driver under contract, from the stored profile; the office's salary and races left win over the
     * profile's. Null when the office says there is none.
     *
     * @param array<string, mixed> $c
     * @return ?array{current: Current, overall: string}
     * @throws \UnexpectedValueException a driver is under contract but the profile is not usable, or the overall,
     *                                   salary or races left is known from neither the office nor the profile
     */
    private static function currentDriver(RecruitmentService $recruitment, array $c, ?string $division): ?array
    {
        $office = self::arr($c['office'] ?? null);
        if (array_key_exists('driId', $office)) {
            $id = is_scalar($office['driId']) ? trim((string) $office['driId']) : '';
            if ($id === '' || $id === '0') {
                return null;
            }
        }
        if (!is_array($c['driver_profile'] ?? null)) {
            throw new \UnexpectedValueException('Driver profile missing');
        }
        $profile = self::arr($c['driver_profile']);

        $rating = null;
        if ($division !== null) {
            try {
                $rating = $recruitment->rateProfile($profile, $division);
            } catch (NoBaselineException) {
                $rating = null;
            }
        }
        $overall = $profile['overall'] ?? null;
        $salary = self::intOrNull($office['driSalary'] ?? null) ?? self::intOrNull($profile['salary'] ?? null);
        $racesLeft = self::intOrNull($office['driRacesLeft'] ?? null)
            ?? self::intOrNull($profile['racesLeft'] ?? null);
        if (!is_numeric($overall) || $salary === null || $racesLeft === null) {
            throw new \UnexpectedValueException('Driver contract figures missing');
        }
        $name = $profile['driName'] ?? null;
        $name = is_string($name) ? html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $retiring = $profile['retiring'] ?? null;
        $blocked = $profile['errorMsgExtend'] ?? null;
        $overallText = number_format(round((float) $overall, 1), 1, '.', '');

        return [
            'current' => [
                'name' => $name,
                'rating' => $rating,
                // Up, so a fraction above the cap counts as over it.
                'oa' => (int) ceil((float) $overall),
                'age' => self::intOrNull($profile['age'] ?? null) ?? 0,
                'salary' => $salary,
                'races_left' => $racesLeft,
                'retiring' => is_numeric($retiring) && (float) $retiring > 0,
                'renew_fee' => self::intOrNull($profile['seventeenRaceRenewFee'] ?? null),
                'renew_salary' => self::intOrNull($profile['seventeenRaceRenewSalary'] ?? null),
                'extension_blocked' => is_string($blocked) && trim($blocked) !== '',
            ],
            'overall' => str_ends_with($overallText, '.0') ? substr($overallText, 0, -2) : $overallText,
        ];
    }

    /**
     * The market rows rated for $division; null when the division has no baseline to rate against.
     *
     * @param list<mixed> $rows
     * @return ?list<array<string, mixed>>
     */
    private static function rated(RecruitmentService $recruitment, array $rows, string $division): ?array
    {
        try {
            return $recruitment->rated($rows, $division);
        } catch (NoBaselineException) {
            return null;
        }
    }

    /**
     * The track ids of the season's races from the next one on, and how many there are. Without a calendar the
     * count comes from the race number and no track is known.
     *
     * @param array<string, mixed> $c
     * @return array{ids: list<int>, left: int}
     */
    private static function racesAhead(array $c, int $raceNb): array
    {
        $calendar = self::list($c['season_calendar'] ?? null);
        if ($calendar === []) {
            return ['ids' => [], 'left' => max(0, SeasonObjective::RACES - $raceNb + 1)];
        }

        $ids = [];
        $left = 0;
        foreach ($calendar as $row) {
            if ((self::intOrNull($row['race'] ?? null) ?? 0) < $raceNb) {
                continue;
            }
            $left++;
            $id = self::intOrNull($row['track_id'] ?? null);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return ['ids' => $ids, 'left' => $left];
    }

    /**
     * The group's average driver salary, from the managers whose salary is known; null when none is.
     *
     * @param array<string, mixed> $c
     */
    private static function groupDriverSalary(array $c): ?int
    {
        $salaries = [];
        foreach (self::list(self::arr($c['group_staff'] ?? null)['managers'] ?? null) as $manager) {
            $salary = $manager['driSal'] ?? null;
            if (is_numeric($salary) && (float) $salary > 0) {
                $salaries[] = (float) $salary;
            }
        }

        return $salaries === [] ? null : (int) round(array_sum($salaries) / count($salaries));
    }

    /**
     * @param DriverAdvice $advice
     * @param Line $line
     * @param ?string $overall the current driver's overall as GPRO gives it
     * @return DriverPanel
     */
    private static function driverPanel(array $advice, array $line, ?string $overall, ?string $division): array
    {
        $current = $advice['current'];
        $extension = $advice['extension'];
        $average = $advice['group_average'];
        $hiring = in_array($advice['verdict'], ['hire', 'replace'], true);
        $shortlist = $hiring ? $advice['shortlist'] : [];

        $out = [];
        foreach ($hiring ? self::OUT_LABELS : [] as $key => $label) {
            if ($advice['out'][$key] > 0) {
                $out[] = ['label' => $label, 'count' => $advice['out'][$key]];
            }
        }
        $notes = [];
        if ($shortlist !== []) {
            $notes[] = self::OFFER_NOTE;
        }
        if (!$advice['market_known']) {
            $notes[] = 'Driver market unavailable: nobody was compared';
        }
        if ($average === null) {
            $notes[] = 'Group salaries unknown: salary line not applied';
        }
        if (!$advice['finances_known']) {
            $notes[] = 'Finances unknown: only your cash balance was checked';
        }

        return [
            'verdict' => $advice['verdict'],
            'reason' => $line['reason'],
            'answer' => $line['answer'],
            'figure' => $line['figure'],
            'current' => $current === null ? null : [
                'name' => $current['name'],
                'rating' => $current['rating'] === null ? null : number_format($current['rating'], 1),
                'overall' => $overall ?? (string) $current['oa'],
                // Elite has no cap; its configured value only keeps every Elite driver inside it.
                'cap' => $division === 'Elite' ? null : $advice['cap'],
                'age' => $current['age'],
                'salary' => Money::short($current['salary']),
                'races_left' => $current['races_left'],
            ],
            'group_average' => $average === null ? null : Money::short($average),
            'extension' => $extension === null ? null : [
                'fee' => Money::short($extension['fee']),
                'salary' => Money::short($extension['salary']),
                'exact' => $extension['exact'],
            ],
            'shortlist' => array_map(static fn (array $pick): array => [
                'name' => $pick['name'],
                'rating' => number_format($pick['rating'], 1),
                'gain' => $pick['gain'] === null
                    ? null
                    : ($pick['gain'] > 0 ? '+' : '') . number_format($pick['gain'], 1),
                'salary' => Money::short($pick['salary']),
                'to_sign' => Money::short($pick['one_off']),
                'age' => $pick['age'],
                'overall' => $pick['oa'],
                'favourites' => $pick['favourites'],
                'fits' => match ($pick['fits']) {
                    'plan' => 'In the plan',
                    'cuts' => 'Cuts ' . Money::short($pick['cut']) . ' from upgrades, training and testing',
                    'unknown' => 'Finances unknown',
                },
            ], $shortlist),
            'out' => $out,
            'notes' => $notes,
        ];
    }

    /**
     * @param array<string, mixed> $c
     * @return ?array<string, array{level: int, start: int|float, track_base: int|float, training?: int|float}>
     */
    private function wearParts(array $c): ?array
    {
        $wear = $c['wear'] ?? null;
        if (!is_array($wear) || isset($wear['error']) || !is_array($wear['parts'] ?? null)) {
            return null;
        }

        /** @var array<string, array{level: int, start: int|float, track_base: int|float, training?: int|float}> $parts */
        $parts = $wear['parts'];

        return $parts;
    }

    /**
     * Each part's wear now: the projection's start, or the car's own figures when the track has no wear to project.
     *
     * @param array<string, mixed> $c
     * @return array<string, float|int>
     */
    private function carWear(array $c): array
    {
        $parts = $this->wearParts($c);
        if ($parts !== null) {
            return array_map(static fn (array $part): float|int => $part['start'], $parts);
        }

        $car = self::arr($c['car'] ?? null);
        $wear = [];
        foreach (CarWearService::PARTS_MAP as $label => $map) {
            if (is_numeric($car[$map['wear']] ?? null)) {
                $wear[$label] = (int) $car[$map['wear']];
            }
        }

        return $wear;
    }

    /**
     * The highest CTR the driver's energy allows at the next race, from the office's energy and Q2 flag. A model
     * that fails to load falls back to the estimate table rather than costing the card its CTR line.
     *
     * @param Context $ctx
     * @param list<Round> $rounds
     * @param array<string, mixed> $c
     * @return EnergyCap
     */
    private function energyCap(array $ctx, array $rounds, array $c): array
    {
        $office = self::arr($c['office'] ?? null);
        $division = self::stringOrNull($c['division'] ?? null);
        $driEnergy = is_numeric($office['driEnergy'] ?? null) ? (int) $office['driEnergy'] : null;
        $q2Done = OfficeFlags::done($office, 'doneQ2');
        $stamina = (int) (self::arr($c['driver'] ?? null)['stamina'] ?? 0);

        $next = null;
        foreach ($rounds as $round) {
            if ($round['race'] === $ctx['raceNb']) {
                $next = $round['track_name'];
                break;
            }
        }
        $next ??= self::stringOrNull($c['track_name'] ?? null);
        $laps = $next === null ? 0 : (int) ($this->tracks->findByName($next)['laps'] ?? 0);

        try {
            $model = $this->ctrModel->energy($division, $ctx['season']);
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);
            $model = EnergyModel::fallback();
        }

        return $model->cap($driEnergy, $q2Done, $laps, $stamina, $division);
    }

    private function placeGap(int $season): PlaceGap
    {
        try {
            return $this->ctrModel->placeGap($season);
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);

            return PlaceGap::fallback();
        }
    }

    /**
     * Without a plan: when each forced or stuck part reaches 100 % at the CTR the card shows, and what its smoke
     * costs in places and in an expected break. A failure costs the card only its smoke quotes.
     *
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @return array<string, SmokeQuote>
     */
    private function smokeQuotes(array $ctx, EngineerInputs $inputs, array $c): array
    {
        try {
            return $this->quoteSmoke($ctx, $inputs, $c);
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);

            return [];
        }
    }

    /**
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @return array<string, SmokeQuote>
     */
    private function quoteSmoke(array $ctx, EngineerInputs $inputs, array $c): array
    {
        $parts = $this->wearParts($c);
        $name = self::stringOrNull($c['track_name'] ?? null);
        $track = $name === null ? null : $this->tracks->findByName($name);
        $laps = (int) ($track['laps'] ?? 0);
        if ($parts === null || $track === null || $laps <= 0) {
            return [];
        }

        $forced = array_column($inputs->wearAdvice['swap'] ?? [], 'part');
        $names = array_values(array_unique([...$forced, ...$inputs->stuckSmoke]));
        $ctr = min($inputs->ctrCeiling ?? $inputs->currentCtr, $inputs->energyCap ?? 100);

        $division = self::stringOrNull($c['division'] ?? null);
        $pace = CtrPace::secondsPerPointPerLap(
            (float) ($track['lap_length'] ?? 0.0),
            (float) ($track['avg_speed'] ?? 0.0),
            $this->ctrGainFraction,
        );
        $secondsPerPlace = $this->placeGap($ctx['season'])->secondsPerPlace($division, $laps);
        $perPlace = PrizeTable::perPlace($division);
        $pos = $ctx['objective']['numbers']['projected_pos'] ?? null;
        $prize = $pos === null ? 0 : PrizeTable::at($division, $pos);
        $priced = $pace > 0 && $secondsPerPlace > 0 && $perPlace > 0 && $prize > 0;

        $driverFactor = $this->wear->driverFactor(self::arr($c['driver'] ?? null));
        $advice = self::arr($c['swap_advice'] ?? null);
        $quotes = [];
        foreach ($names as $part) {
            $row = $parts[$part] ?? null;
            if ($row === null) {
                continue;
            }
            $start = (float) $row['start'] + (float) ($row['training'] ?? 0);
            $raceWear = $this->wear->raceWear((float) $row['track_base'], (int) $row['level'], $driverFactor, $ctr);
            $risk = SmokeRisk::for($start, round($raceWear, 1), $laps);
            if ($risk === null) {
                continue;
            }
            $quotes[$part] = [
                'risk' => $risk,
                'start' => $start,
                'price' => $priced ? SmokeCost::price($risk, $pace, $secondsPerPlace, $perPlace, $prize) : null,
                'cost' => self::recommendedCost($advice[$part] ?? null),
            ];
        }

        return $quotes;
    }

    /**
     * What the Cockpit's recommended replacement for a part costs; null when it has none.
     */
    private static function recommendedCost(mixed $advice): ?int
    {
        foreach (self::list(self::arr($advice)['options'] ?? null) as $option) {
            if (($option['recommended'] ?? false) === true && is_numeric($option['cost'] ?? null)) {
                return (int) $option['cost'];
            }
        }

        return null;
    }

    /**
     * PHA demand per race from the season calendar; null for a race whose track is unknown.
     *
     * @param array<string, mixed> $c
     * @return array<int, ?Demand>
     */
    private function demands(array $c): array
    {
        $out = [];
        foreach (self::list($c['season_calendar'] ?? null) as $row) {
            $power = $row['power'] ?? null;
            $handling = $row['handling'] ?? null;
            $acceleration = $row['acceleration'] ?? null;
            $out[(int) $row['race']] = is_numeric($power) && is_numeric($handling) && is_numeric($acceleration)
                ? ['power' => $power + 0, 'handling' => $handling + 0, 'acceleration' => $acceleration + 0]
                : null;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $c
     * @return list<Round>
     */
    private function rounds(array $c): array
    {
        $calendar = self::list($c['season_calendar'] ?? null);
        $names = [];
        foreach ($calendar as $row) {
            $name = (string) ($row['track_name'] ?? '');
            if ($name !== '') {
                $names[] = $name;
            }
        }
        $bases = $this->wear->trackBaseWearByName($names);

        return array_map(static function (array $row) use ($bases): array {
            $name = $row['track_name'] ?? null;

            return [
                'race' => (int) $row['race'],
                'track_name' => $name === null ? null : (string) $name,
                'base' => $name !== null ? ($bases[(string) $name] ?? null) : null,
            ];
        }, $calendar);
    }

    /**
     * @param array<string, mixed> $c
     * @param list<Round> $rounds
     */
    private function pushAdvice(array $c, array $rounds, int $raceNb): ?string
    {
        if ($rounds === []) {
            return null;
        }

        $car = self::arr($c['car'] ?? null);
        $rows = $this->planner->seasonWear(
            $rounds,
            $raceNb,
            $this->wear->driverFactor(self::arr($c['driver'] ?? null)),
            $this->planner->partsFrom($car, [], []),
            $this->planner->partPrices($car),
        );
        foreach ($rows as $row) {
            if ($row['race'] === $raceNb) {
                return $row['advice'];
            }
        }

        return null;
    }

    /**
     * Zero when nothing is forced; null when something is but the cost is not known.
     *
     * @param list<mixed> $forced
     * @param ?array<string, mixed> $swapPlan
     */
    private function forcedSwapCost(array $forced, ?array $swapPlan): ?int
    {
        if ($forced === []) {
            return 0;
        }

        return is_numeric($swapPlan['cost'] ?? null) ? (int) $swapPlan['cost'] : null;
    }

    /**
     * With the setup stale the weather is withheld, so the advice is computed dry only to
     * let the engineer say "after you save the setup" instead of dropping the line.
     *
     * @param array<string, mixed> $driver
     * @param ?array<string, mixed> $track
     * @param ?array<string, mixed> $weather
     * @return ?Risk
     */
    private function risk(
        array $driver,
        ?array $track,
        ?array $weather,
        bool $stale,
        int $season,
    ): ?array {
        if ($track === null || ($weather === null && !$stale)) {
            return null;
        }

        return $this->riskAdvisor->advise(
            $driver,
            [
                'overtaking' => self::stringOrNull($track['overtaking'] ?? null),
                'grip' => self::stringOrNull($track['grip'] ?? null),
                'tyre_wear' => self::stringOrNull($track['tyre_wear'] ?? null),
                'distance' => (float) ($track['distance'] ?? 0),
            ],
            (bool) ($weather['race_start_wet'] ?? false),
            (float) ($weather['race_rain_avg'] ?? 0.0),
            null,
            $this->riskCurves?->curve($season) ?? RiskCurve::fallback(),
        );
    }

    /**
     * How many boost stints the next race is worth, weighed against the plan the card shows. Null hides the
     * line: no track row, no weather yet, or no boost coefficient. A failure costs the card only this line.
     *
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @return ?BoostAdvice
     */
    private function boostAdvice(array $ctx, EngineerInputs $inputs, array $c): ?array
    {
        try {
            return $this->adviseBoost($ctx, $inputs, $c);
        } catch (\Throwable $e) {
            error_log('[Engineer] ' . $e::class);

            return null;
        }
    }

    /**
     * @param Context $ctx
     * @param array<string, mixed> $c
     * @return ?BoostAdvice
     */
    private function adviseBoost(array $ctx, EngineerInputs $inputs, array $c): ?array
    {
        $name = self::stringOrNull($c['track_name'] ?? null);
        $track = $name === null ? null : $this->tracks->findByName($name);
        $weather = self::arrOrNull($c['weather'] ?? null);
        if ($track === null || ($weather === null && !$inputs->weatherStale)) {
            return null;
        }
        $coeff = $track[($weather['race_start_wet'] ?? false) ? 'boost_wet' : 'boost_dry'] ?? null;
        $laps = (int) ($track['laps'] ?? 0);
        if (!is_numeric($coeff) || $laps <= 0) {
            return null;
        }

        $plan = $inputs->plan;
        $ctr = $plan === null
            ? min($inputs->ctrCeiling ?? $inputs->currentCtr, $inputs->energyCap ?? 100)
            : $plan['ctr'];
        $division = self::stringOrNull($c['division'] ?? null);
        $rating = self::stringOrNull($track['overtaking'] ?? null);
        $places = BoostPlanner::placesPerStint(
            $ctr,
            CtrPace::secondsPerPointPerLap(
                (float) ($track['lap_length'] ?? 0.0),
                (float) ($track['avg_speed'] ?? 0.0),
                $this->ctrGainFraction,
            ),
            $this->placeGap($ctx['season'])->secondsPerPlace($division, $laps),
            $rating,
        );

        $parts = $this->wearParts($c);
        if ($parts === null) {
            $choice = [
                'stints' => BoostPlanner::MAX_STINTS,
                'places' => round(BoostPlanner::MAX_STINTS * $places, 1),
                'gain' => 0,
                'cost' => 0,
                'blocked' => null,
            ];
        } elseif ($inputs->weekend !== null) {
            $problem = $inputs->weekend->problem;
            $choice = $this->boostPlanner->plan(
                $this->weekendPlanner->reopen($inputs->weekend),
                $inputs->weekend->plan(),
                $problem->races[0]['base'] ?? [],
                $problem->driverFactor,
                $laps,
                $places,
                (int) round($places * $inputs->weekend->plan()['place_now']),
            );
        } else {
            $driverFactor = $this->wear->driverFactor(self::arr($c['driver'] ?? null));
            $choice = $this->boostPlanner->withoutPlan($parts, $driverFactor, $ctr, $laps, $places);
        }

        return $choice + [
            'litres' => $this->boost->extraFuel(
                $choice['stints'] * BoostPlanner::LAPS_PER_STINT,
                $this->fuel->lapLength($track),
                (float) $coeff,
            ),
            'weighed' => $parts !== null,
            'most' => $inputs->weekend === null,
            'pace_known' => $places > 0.0 && PrizeTable::perPlace($division) > 0,
            'hard_to_pass' => BoostPlanner::hardToPass($rating),
        ];
    }

    /**
     * The latest stored standings on entering a race up to the next one: a newer row is a
     * future race and must not leak in.
     *
     * @return ?array<string, mixed>
     */
    private function standingsRow(int $userId, int $season, int $raceNb): ?array
    {
        $row = null;
        foreach ($this->standings->forSeason($userId, $season) as $candidate) {
            if ((int) $candidate['race'] <= $raceNb) {
                $row = $candidate;
            }
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private static function arr(mixed $value): array
    {
        /** @var array<string, mixed> */
        return is_array($value) ? $value : [];
    }

    /**
     * @return ?array<string, mixed>
     */
    private static function arrOrNull(mixed $value): ?array
    {
        /** @var ?array<string, mixed> */
        return is_array($value) ? $value : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        /** @var list<array<string, mixed>> */
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @return array<string, float>
     */
    private static function floats(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $number) {
            if (is_numeric($number)) {
                $out[(string) $key] = (float) $number;
            }
        }

        return $out;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
