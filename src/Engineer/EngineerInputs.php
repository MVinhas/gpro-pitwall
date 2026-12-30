<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * @phpstan-import-type InForce from SeasonObjective
 * @phpstan-import-type Plan from SeasonPlan
 * @phpstan-import-type StaffStanding from GroupStanding
 * @phpstan-import-type TyreAdvice from TyreSupplierAdvisor
 * @phpstan-import-type DriverAdvice from DriverHiringAdvisor
 * @phpstan-type SmokePrice array{time: int, break: int, total: int}
 * @phpstan-type SmokeQuote array{
 *     risk: SmokeRisk,
 *     start: float,
 *     price: ?SmokePrice,
 *     cost: ?int
 * }
 * @phpstan-import-type Outlook from CashOutlook
 * @phpstan-type PartAdvice array{part: string, level: int, start: int, est: float, end: float}
 * @phpstan-type WearAdvice array{
 *     swap: list<PartAdvice>,
 *     risky: list<PartAdvice>,
 *     watch: list<PartAdvice>,
 *     headline: string
 * }
 * @phpstan-type TestingTarget array{
 *     offset: int,
 *     season: string,
 *     race: int,
 *     track_id: ?int,
 *     track_name: ?string,
 *     power: ?int,
 *     handling: ?int,
 *     acceleration: ?int
 * }
 * @phpstan-type Risk array{
 *     overtake: int, defend: int, source?: string, races?: int, needed?: int,
 *     places?: float|null, usual?: array{int, int}|null, factors?: list<string>
 * }
 * @phpstan-import-type BoostBlock from BoostPlanner
 * @phpstan-type BoostAdvice array{
 *     stints: int, litres: int, weighed: bool, most: bool, pace_known: bool, hard_to_pass: bool,
 *     places: float, gain: int, cost: int, blocked: ?BoostBlock}
 */
final readonly class EngineerInputs
{
    /**
     * @param InForce $objective
     * @param Outlook $outlook
     * @param ?WearAdvice $wearAdvice
     * @param ?array{name: string, score: float, cost: int, gains: array<string, float>} $trainingPick
     * @param ?TestingTarget $testingTarget
     * @param ?Risk $risk
     * @param ?BoostAdvice $boost the boost stints advised for this race and why; null hides the line
     * @param ?Plan $plan
     * @param ?StaffStanding $staffStanding
     * @param int $testingLaps the testing laps counted in the wear when there is no plan
     * @param ?TyreAdvice $tyreAdvice set only while GPRO's tyre contract window is open and unsigned
     * @param list<string> $stuckSmoke parts that reach 100 % this race even at CTR 0, while the car is updated
     * @param ?int $energyCap the highest CTR the driver's energy allows, on every path with or without a plan
     * @param ?int $energyStart the driver's expected energy at the race start, when the office reports it
     * @param ?string $trainingChoice the manager's call for this race's training: 'do', 'skip' or none
     * @param ?string $testingChoice the manager's call for this race's testing: 'do', 'skip' or none
     * @param ?TestingGate $testingGate null reads as closed
     * @param array<string, SmokeQuote> $smoke without a plan: when each forced or stuck part reaches 100 % this
     *                                         race, and what its smoke costs
     * @param ?DriverAdvice $driverAdvice
     * @param ?string $unknownTrack the next race's track when Pitwall has no row and so no wear for it
     * @param array<string, float|int> $carWear part label => wear % now, read from the car without the track
     * @param ?WeekendAdvice $weekend the weekend solved; null while the season can't be planned
     * @param ?Course $course the driver course the plan weighed
     * @param ?Course $staffCourse the staff course the plan weighed
     */
    public function __construct(
        public array $objective,
        public array $outlook,
        public int $cash,
        public int $currentCtr,
        public ?int $ctrCeiling,
        public ?string $pushAdvice,
        public ?array $wearAdvice,
        public ?int $forcedSwapCost,
        public ?array $trainingPick,
        public ?array $testingTarget,
        public ?string $testingTrack,
        public int $testingCost,
        public ?array $risk,
        public ?array $boost,
        public bool $weatherStale,
        public ?array $plan,
        public ?array $staffStanding = null,
        public int $testingLaps = 0,
        public ?array $tyreAdvice = null,
        public ?string $division = null,
        public bool $carUpdated = false,
        public bool $tested = false,
        public bool $driverTrained = false,
        public array $stuckSmoke = [],
        public ?int $energyCap = null,
        public bool $energyEstimate = false,
        public ?int $energyStart = null,
        public ?string $trainingChoice = null,
        public ?string $testingChoice = null,
        public ?TestingGate $testingGate = null,
        public int $season = 0,
        public int $race = 0,
        public array $smoke = [],
        public ?array $driverAdvice = null,
        public ?string $unknownTrack = null,
        public array $carWear = [],
        public ?WeekendAdvice $weekend = null,
        public ?Course $course = null,
        public ?Course $staffCourse = null,
        public bool $staffTrained = false,
    ) {
    }

    /**
     * @param array<string, SmokeQuote> $smoke
     */
    public function withSmoke(array $smoke): self
    {
        return clone($this, ['smoke' => $smoke]);
    }

    /**
     * @param ?BoostAdvice $advice
     */
    public function withBoost(?array $advice): self
    {
        return clone($this, ['boost' => $advice]);
    }

    /**
     * @param ?TyreAdvice $advice
     */
    public function withTyreAdvice(?array $advice): self
    {
        return clone($this, ['tyreAdvice' => $advice]);
    }

    /**
     * @param ?DriverAdvice $advice
     */
    public function withDriverAdvice(?array $advice): self
    {
        return clone($this, ['driverAdvice' => $advice]);
    }
}
