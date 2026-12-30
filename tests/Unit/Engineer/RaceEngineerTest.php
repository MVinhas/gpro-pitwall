<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\EngineerInputs;
use App\Engineer\Money;
use App\Engineer\RaceEngineer;
use App\Engineer\SeasonObjective;
use App\Engineer\SmokeRisk;
use App\Engineer\TestingGate;
use App\Service\CarWearPlannerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RaceEngineer::class)]
#[CoversClass(EngineerInputs::class)]
final class RaceEngineerTest extends TestCase
{
    private const array KEYS = ['objective', 'cash', 'parts', 'testing', 'training', 'ctr', 'risk', 'boost'];

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function objective(?string $objective, array $o = []): array
    {
        return $o + [
            'objective' => $objective,
            'label' => $objective === null ? 'Objective unknown' : ucfirst($objective),
            'pinned' => false,
            'proposed' => $objective,
            'warning' => null,
            'early' => false,
            'cash_alarm' => false,
            'over' => false,
            'numbers' => [],
            'reasons' => ['Projected to finish P3'],
        ];
    }

    /**
     * @return array{known: bool, committed: ?int, income: ?int, free_cash: ?int, end_committed: ?int}
     */
    private function outlook(?int $free): array
    {
        return [
            'known' => $free !== null,
            'committed' => $free === null ? null : 1,
            'income' => $free === null ? null : 1,
            'free_cash' => $free,
            'end_committed' => $free,
        ];
    }

    /**
     * @param array<string, mixed> $o
     */
    private function inputs(array $o = []): EngineerInputs
    {
        $o += [
            'objective' => $this->objective(SeasonObjective::PROMOTE),
            'outlook' => $this->outlook(5_000_000),
            'cash' => 1_000_000,
            'currentCtr' => 30,
            'ctrCeiling' => 45,
            'pushAdvice' => CarWearPlannerService::ADVICE_NORMAL,
            'wearAdvice' => null,
            'forcedSwapCost' => null,
            'trainingPick' => ['name' => 'Talent course', 'score' => 1.0, 'cost' => 85_000, 'gains' => []],
            'testingTarget' => [
                'offset' => 1,
                'season' => 'current',
                'race' => 10,
                'track_id' => 5,
                'track_name' => 'Monza',
                'power' => 3,
                'handling' => 4,
                'acceleration' => 5,
            ],
            'testingTrack' => 'Silverstone',
            'testingCost' => 300_000,
            'risk' => ['overtake' => 40, 'defend' => 25],
            'boost' => $this->boost(),
            'weatherStale' => false,
            'plan' => null,
            'testingGate' => $this->gate(TestingGate::OPEN),
        ];

        return new EngineerInputs(...$o);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(EngineerInputs $in, string $key): array
    {
        foreach (RaceEngineer::brief($in) as $line) {
            if ($line['key'] === $key) {
                return $line;
            }
        }
        $this->fail("No $key line");
    }

    /**
     * @return array<string, mixed>
     */
    private function wearAdvice(): array
    {
        $engine = ['part' => 'Engine', 'level' => 3, 'start' => 80, 'est' => 25.0, 'end' => 105.0];

        return ['swap' => [$engine], 'risky' => [], 'watch' => [], 'headline' => 'x'];
    }

    public function testLinesComeInFixedOrder(): void
    {
        $keys = array_column(RaceEngineer::brief($this->inputs()), 'key');

        $this->assertSame(self::KEYS, $keys);
    }

    public function testEveryLineCarriesItsStep(): void
    {
        $staff = ['rank' => 27, 'of' => 30, 'own' => 41, 'band' => 'top', 'band_average' => 63, 'nudge' => true];
        $in = $this->inputs(['tyreAdvice' => $this->tyreAdvice(), 'staffStanding' => $staff, 'staffTrained' => true]);

        $lines = RaceEngineer::brief($in);

        $this->assertSame(
            ['objective', 'tyres', 'cash', 'staff', 'parts', 'testing', 'training', 'staff_training', 'ctr', 'risk', 'boost'],
            array_column($lines, 'key'),
        );
        foreach ($lines as $line) {
            $this->assertSame(RaceEngineer::STEPS[$line['key']], $line['step'], $line['key']);
        }
        $this->assertSame(
            ['season', 'season', 'season', 'season', 'car', 'prep', 'prep', 'prep', 'race', 'race', 'race'],
            array_column($lines, 'step'),
        );
    }

    public function testStaleLineIsASeasonLine(): void
    {
        $this->assertSame('season', RaceEngineer::stale()['step']);
    }

    public function testUpdatedCarSaysSoAndDropsUpgrades(): void
    {
        $in = $this->inputs(['carUpdated' => true]);

        $parts = $this->line($in, 'parts');

        $this->assertSame('Car updated', $parts['answer']);
        $this->assertSame('One update per race; the plan reads the car as it is now', $parts['reason']);
        $this->assertSame('ink', $parts['tone']);
        $this->assertNull($parts['figure']);
        $this->assertSame('/cockpit#cockpit-wear', $parts['anchor']);
        $this->assertNotContains('upgrades', array_column(RaceEngineer::brief($in), 'key'));
    }

    public function testUpdatedCarWithTwoSmokingPartsIsAmberOnPartsAndCtr(): void
    {
        $in = $this->inputs(['ctrCeiling' => 0, 'carUpdated' => true, 'stuckSmoke' => ['Engine', 'Brakes']]);

        $parts = $this->line($in, 'parts');
        $ctr = $this->line($in, 'ctr');

        $this->assertSame('Car updated', $parts['answer']);
        $this->assertSame('amber', $parts['tone']);
        $this->assertSame(
            'Engine, Brakes reach 100 % this race: expect smoke and lost time, and a retirement if it comes early; '
                . 'no more changes until the next race',
            $parts['reason'],
        );
        $this->assertSame(
            'Engine, Brakes reach 100 % this race and the car is already updated: CTR 0 keeps their wear lowest',
            $ctr['reason'],
        );
    }

    public function testUpdatedCarWithOneSmokingPartSaysItsWear(): void
    {
        $in = $this->inputs(['ctrCeiling' => 0, 'carUpdated' => true, 'stuckSmoke' => ['Engine']]);

        $this->assertSame('amber', $this->line($in, 'parts')['tone']);
        $this->assertSame(
            'Engine reaches 100 % this race and the car is already updated: CTR 0 keeps its wear lowest',
            $this->line($in, 'ctr')['reason'],
        );
    }

    public function testUpdatedCarWithoutAPlanStillSaysCarUpdated(): void
    {
        $in = $this->inputs(['plan' => null, 'carUpdated' => true]);

        $this->assertSame('Car updated', $this->line($in, 'parts')['answer']);
        $this->assertSame('ink', $this->line($in, 'parts')['tone']);
    }

    public function testWithoutAPlanStuckPartsExplainTheZeroCtr(): void
    {
        $in = $this->inputs([
            'plan' => null,
            'ctrCeiling' => 0,
            'carUpdated' => true,
            'stuckSmoke' => ['Engine'],
        ]);

        $this->assertSame(
            'Engine reaches 100 % this race and the car is already updated: CTR 0 keeps its wear lowest',
            $this->line($in, 'ctr')['reason'],
        );
        $this->assertSame('amber', $this->line($in, 'parts')['tone']);
    }

    public function testDoneTestingAndTrainingSpendNothing(): void
    {
        $done = $this->inputs(['tested' => true, 'driverTrained' => true]);

        $testing = $this->line($done, 'testing');
        $trained = $this->line($done, 'training');

        $this->assertSame('Testing done this race', $testing['answer']);
        $this->assertNull($testing['figure']);
        $this->assertSame('ink', $testing['tone']);
        $this->assertSame('/cockpit#cockpit-testing', $testing['anchor']);
        $this->assertSame('Driver trained this race', $trained['answer']);
        $this->assertNull($trained['figure']);
        $this->assertSame('ink', $trained['tone']);
        $this->assertSame('/cockpit#cockpit-training', $trained['anchor']);
    }

    public function testDoneLinesShowEvenWhenNothingWasOffered(): void
    {
        $in = $this->inputs(['trainingPick' => null, 'testingGate' => $this->gate(TestingGate::CLOSED), 'tested' => true, 'driverTrained' => true]);

        $this->assertSame('Driver trained this race', $this->line($in, 'training')['answer']);
        $this->assertSame('Testing done this race', $this->line($in, 'testing')['answer']);
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function tyreAdvice(array $o = []): array
    {
        return $o + [
            'pick' => 'Badyear', 'cost' => 4_800_000, 'best' => 'Badyear', 'reason' => 'best', 'wet_edge' => false,
            'talent' => 150, 'baseline' => 193, 'finances_known' => true, 'rows' => [],
        ];
    }

    public function testTheTyreLineFollowsTheObjective(): void
    {
        $lines = RaceEngineer::brief($this->inputs(['tyreAdvice' => $this->tyreAdvice(), 'division' => 'Pro']));

        $this->assertSame('tyres', $lines[1]['key']);
        $this->assertSame('Sign Badyear', $lines[1]['answer']);
        $this->assertSame('$4.8M a race', $lines[1]['figure']);
        $this->assertSame('/engineer#engineer-tyres', $lines[1]['anchor']);
        $this->assertSame('ink', $lines[1]['tone']);
        $this->assertSame('cash', $lines[2]['key']);
    }

    public function testNoAdviceMeansNoTyreLine(): void
    {
        $this->assertNotContains('tyres', array_column(RaceEngineer::brief($this->inputs()), 'key'));
    }

    public function testASeasonOverBriefHasNoTyreLine(): void
    {
        $over = $this->objective(null, ['over' => true, 'reasons' => []]);

        $lines = RaceEngineer::brief($this->inputs(['objective' => $over, 'tyreAdvice' => $this->tyreAdvice()]));

        $this->assertSame(['objective'], array_column($lines, 'key'));
    }

    public function testTheBestBalanceReason(): void
    {
        $line = $this->line($this->inputs(['tyreAdvice' => $this->tyreAdvice(), 'division' => 'Pro']), 'tyres');

        $this->assertSame('Best balance for your calendar', $line['reason']);
    }

    public function testABandPickNamesTheBestAndWhatItSaves(): void
    {
        $advice = $this->tyreAdvice([
            'pick' => 'Dunnolop', 'cost' => 3_800_000, 'best' => 'Badyear', 'reason' => 'band',
            'rows' => [
                ['name' => 'Badyear', 'cost' => 4_800_000],
                ['name' => 'Dunnolop', 'cost' => 3_800_000],
            ],
        ]);

        $line = $this->line($this->inputs(['tyreAdvice' => $advice, 'division' => 'Pro']), 'tyres');

        $this->assertSame('Sign Dunnolop', $line['answer']);
        $this->assertSame('$3.8M a race', $line['figure']);
        $this->assertSame('Within 10% of Badyear, and $1M a race cheaper', $line['reason']);
    }

    public function testAFinancesShortPickSaysItIsTheCheapestAllowed(): void
    {
        $advice = $this->tyreAdvice(['reason' => 'budget_short', 'wet_edge' => true]);

        $line = $this->line($this->inputs(['tyreAdvice' => $advice, 'division' => 'Pro']), 'tyres');

        $this->assertSame('Budget short: cheapest supplier your division allows', $line['reason']);
    }

    public function testTheWetEdgeIsExplained(): void
    {
        $advice = $this->tyreAdvice(['wet_edge' => true, 'talent' => 200, 'baseline' => 193]);

        $line = $this->line($this->inputs(['tyreAdvice' => $advice, 'division' => 'Pro']), 'tyres');

        $this->assertSame(
            "Best balance for your calendar; your driver's talent (200) is at or above the Pro average (193), "
            . 'so rain counts more',
            $line['reason'],
        );
    }

    public function testUnknownFinancesAreSaidSo(): void
    {
        $advice = $this->tyreAdvice(['finances_known' => false]);

        $line = $this->line($this->inputs(['tyreAdvice' => $advice, 'division' => 'Pro']), 'tyres');

        $this->assertSame('Best balance for your calendar; finances unknown, picked on performance', $line['reason']);
    }

    public function testSeasonOverReturnsOnlyTheObjective(): void
    {
        $over = $this->objective(null, ['over' => true, 'label' => 'Season over — promoted, P2', 'reasons' => []]);

        $lines = RaceEngineer::brief($this->inputs(['objective' => $over]));

        $this->assertCount(1, $lines);
        $this->assertSame('objective', $lines[0]['key']);
        $this->assertSame('Season over — promoted, P2', $lines[0]['answer']);
    }

    public function testObjectiveLineCarriesLabelAndFirstReason(): void
    {
        $line = $this->line($this->inputs(), 'objective');

        $this->assertSame('Promote', $line['answer']);
        $this->assertSame('Projected to finish P3', $line['reason']);
        $this->assertSame('ink', $line['tone']);
        $this->assertNull($line['anchor']);
    }

    public function testObjectiveWarningIsAmberButNotRepeatedAsTheReason(): void
    {
        $warned = $this->objective(SeasonObjective::STAY, ['warning' => 'Negative balance relegates']);

        $line = $this->line($this->inputs(['objective' => $warned]), 'objective');

        $this->assertSame('amber', $line['tone']);
        $this->assertSame('Projected to finish P3', $line['reason']);
    }

    public function testObjectiveWarningAloneLeavesNoReason(): void
    {
        $warned = $this->objective(SeasonObjective::STAY, ['warning' => 'Negative balance relegates', 'reasons' => []]);

        $this->assertSame('', $this->line($this->inputs(['objective' => $warned]), 'objective')['reason']);
    }

    public function testObjectiveFigureCarriesTheSpecNumbers(): void
    {
        $numbers = ['pos' => 5, 'gap' => 6, 'line_pos' => 3, 'races_left' => 9];

        $line = $this->line($this->inputs(['objective' => $this->objective(SeasonObjective::PROMOTE, ['numbers' => $numbers])]), 'objective');

        $this->assertSame('P5 · 6 pts behind P3 · 9 races left', $line['figure']);
    }

    public function testObjectiveFigureOmitsMissingParts(): void
    {
        $inside = ['pos' => 2, 'gap' => 0, 'line_pos' => 3, 'races_left' => 1];
        $blank = ['pos' => null, 'gap' => null, 'line_pos' => null, 'races_left' => null];

        $a = $this->line($this->inputs(['objective' => $this->objective(SeasonObjective::STAY, ['numbers' => $inside])]), 'objective');
        $b = $this->line($this->inputs(['objective' => $this->objective(SeasonObjective::STAY, ['numbers' => $blank])]), 'objective');
        $c = $this->line($this->inputs(['objective' => $this->objective(SeasonObjective::STAY, ['numbers' => ['pos' => 4, 'gap' => null, 'line_pos' => null, 'races_left' => 12]])]), 'objective');

        $this->assertSame('P2 · 1 race left', $a['figure']);
        $this->assertNull($b['figure']);
        $this->assertSame('P4 · 12 races left', $c['figure']);
    }

    public function testNoProposalExplainsWhyInsteadOfRepeatingTheHeader(): void
    {
        $unknown = $this->objective(null, ['reasons' => []]);

        $line = $this->line($this->inputs(['objective' => $unknown]), 'objective');

        $this->assertSame('Objective unknown', $line['answer']);
        $this->assertSame("Your position in the group isn't known yet; treated as Stay", $line['reason']);
    }

    public function testPinWithoutAProposalStillSaysWhyTheEngineerHasNone(): void
    {
        $pinned = SeasonObjective::inForce($this->objective(null, ['reasons' => []]), SeasonObjective::STAY);

        $line = $this->line($this->inputs(['objective' => $pinned]), 'objective');

        $this->assertSame('Your call: Stay (engineer has no proposal)', $line['answer']);
        $this->assertSame("Your position in the group isn't known yet", $line['reason']);
    }

    public function testUnknownCostsLine(): void
    {
        $line = $this->line($this->inputs(['outlook' => $this->outlook(null)]), 'cash');

        $this->assertSame('Costs unknown — sync once after a race', $line['answer']);
        $this->assertSame('ink', $line['tone']);
    }

    public function testNegativeFreeCashIsRed(): void
    {
        $line = $this->line($this->inputs(['outlook' => $this->outlook(-200_000)]), 'cash');

        $this->assertSame('red', $line['tone']);
        $this->assertSame('-$200k', $line['figure']);
    }

    public function testFreeCashBelowForcedRepairsIsAmber(): void
    {
        $line = $this->line($this->inputs(['outlook' => $this->outlook(300_000), 'forcedSwapCost' => 410_000]), 'cash');

        $this->assertSame('amber', $line['tone']);
    }

    public function testFreeCashThatCoversRepairsIsInk(): void
    {
        $line = $this->line($this->inputs(['forcedSwapCost' => 410_000]), 'cash');

        $this->assertSame('ink', $line['tone']);
        $this->assertSame('$5M', $line['figure']);
    }

    public function testPromotePushesToTheCeilingOnAPushRace(): void
    {
        $line = $this->line($this->inputs([
            'objective' => $this->objective(SeasonObjective::PROMOTE),
            'pushAdvice' => CarWearPlannerService::ADVICE_PUSH,
        ]), 'ctr');

        $this->assertSame('CTR 45', $line['answer']);
        $this->assertSame(['label' => 'Use 45', 'href' => '/engineer?cockpit_risk=45'], $line['action']);
        $this->assertStringContainsString('Push', $line['reason']);
        $this->assertStringContainsString('no part breaks', $line['reason']);
        $this->assertSame('/cockpit#cockpit-wear', $line['anchor']);
    }

    public function testPromoteOnANormalRaceAdvisesTheCeilingNotTheCurrentCtr(): void
    {
        $line = $this->line($this->inputs(['objective' => $this->objective(SeasonObjective::PROMOTE)]), 'ctr');

        $this->assertSame('CTR 45', $line['answer']);
    }

    public function testPromoteAdvisesTheCeilingEvenWhenThePlanIsNotRaisingCtr(): void
    {
        $in = $this->inputs(['pushAdvice' => CarWearPlannerService::ADVICE_PUSH]);

        $this->assertSame('CTR 45', $this->line($in, 'ctr')['answer']);
    }

    public function testPickingZeroNeverMakesTheEngineerSuggestZero(): void
    {
        $line = $this->line($this->inputs(['currentCtr' => 0]), 'ctr');

        $this->assertSame('CTR 45', $line['answer']);
        $this->assertSame(['label' => 'Use 45', 'href' => '/engineer?cockpit_risk=45'], $line['action']);
        $this->assertSame('On 0 now', $line['figure']);
    }

    public function testPromoteLowersCtrToTheCeiling(): void
    {
        $line = $this->line($this->inputs(['currentCtr' => 60]), 'ctr');

        $this->assertSame('CTR 45', $line['answer']);
        $this->assertSame('/engineer?cockpit_risk=45', $line['action']['href'] ?? null);
    }

    public function testWithoutAPlanTheReasonSaysSeasonCostsAreUnknown(): void
    {
        $line = $this->line($this->inputs(), 'ctr');

        $this->assertSame('Race rated Normal: the highest CTR where no part breaks; season costs unknown', $line['reason']);
    }

    public function testNoObjectiveFollowsTheStayRule(): void
    {
        $in = $this->inputs([
            'objective' => $this->objective(null),
            'pushAdvice' => CarWearPlannerService::ADVICE_PUSH,
        ]);

        $this->assertSame('CTR 45', $this->line($in, 'ctr')['answer']);
    }

    public function testStayUsesTheSameCeilingAsTheDefault(): void
    {
        $in = $this->inputs([
            'objective' => $this->objective(SeasonObjective::STAY),
            'currentCtr' => 60,
        ]);

        $line = $this->line($in, 'ctr');

        $this->assertSame('CTR 45', $line['answer']);
        $this->assertSame('Race rated Normal: the highest CTR where no part breaks; season costs unknown', $line['reason']);
    }

    public function testNoActionWhenTargetEqualsCurrent(): void
    {
        $line = $this->line($this->inputs(['currentCtr' => 45, 'ctrCeiling' => 45]), 'ctr');

        $this->assertNull($line['action']);
    }

    public function testCtrOmittedWithoutCeiling(): void
    {
        $keys = array_column(RaceEngineer::brief($this->inputs(['ctrCeiling' => null])), 'key');

        $this->assertNotContains('ctr', $keys);
    }

    /**
     * @param array<string, mixed> $o
     */
    private function ctrReason(array $o): string
    {
        return $this->line($this->inputs($o), 'ctr')['reason'];
    }

    public function testAnEnergyCapWithAKnownStartSaysTheStart(): void
    {
        $this->assertSame(
            "Capped at 30: your driver's energy (about 82% at the start) would run out above that",
            $this->ctrReason(['energyCap' => 30, 'energyStart' => 82]),
        );
    }

    public function testAnEstimatedEnergyCapNamesTheDivision(): void
    {
        $this->assertSame(
            "Capped at 35: a rough Amateur estimate of what your driver's energy allows",
            $this->ctrReason([
                'energyCap' => 35, 'energyEstimate' => true, 'energyStart' => 80, 'division' => 'Amateur',
            ]),
        );
    }

    public function testAnEstimatedEnergyCapWithoutADivision(): void
    {
        $this->assertSame(
            "Capped at 35: a rough estimate of what your driver's energy allows",
            $this->ctrReason(['energyCap' => 35, 'energyEstimate' => true]),
        );
    }

    public function testNoPlanPathCapsByEnergy(): void
    {
        $line = $this->line($this->inputs([
            'ctrCeiling' => 40,
            'energyCap' => 25,
            'energyEstimate' => true,
            'division' => 'Rookie',
            'currentCtr' => 30,
        ]), 'ctr');

        $this->assertSame('CTR 25', $line['answer']);
        $this->assertSame("Capped at 25: a rough Rookie estimate of what your driver's energy allows", $line['reason']);
        $this->assertSame(['label' => 'Use 25', 'href' => '/engineer?cockpit_risk=25'], $line['action']);
    }

    public function testNoPlanPathKeepsTheWearCeilingBelowTheEnergyCap(): void
    {
        $line = $this->line($this->inputs(['ctrCeiling' => 40, 'energyCap' => 50, 'energyStart' => 90]), 'ctr');

        $this->assertSame('CTR 40', $line['answer']);
        $this->assertSame('Race rated Normal: the highest CTR where no part breaks; season costs unknown', $line['reason']);
    }

    public function testNothingToSwap(): void
    {
        $line = $this->line($this->inputs(), 'parts');

        $this->assertSame('Nothing to swap', $line['answer']);
        $this->assertSame('ink', $line['tone']);
        $this->assertSame('/cockpit#cockpit-wear', $line['anchor']);
    }

    public function testForcedSwapAmberAndRedWhenUnaffordable(): void
    {
        $base = ['wearAdvice' => $this->wearAdvice(), 'forcedSwapCost' => 410_000];

        $amber = $this->line($this->inputs($base), 'parts');
        $red = $this->line($this->inputs($base + ['outlook' => $this->outlook(100_000)]), 'parts');
        $unknown = $this->line($this->inputs($base + ['outlook' => $this->outlook(null)]), 'parts');

        $this->assertSame('Swap Engine', $amber['answer']);
        $this->assertSame('$410k', $amber['figure']);
        $this->assertSame('amber', $amber['tone']);
        $this->assertSame('red', $red['tone']);
        $this->assertSame('amber', $unknown['tone']);
    }

    public function testForcedSwapIsRedWhenTheBalanceCannotPayItAndTheOutlookIsUnknown(): void
    {
        $base = ['wearAdvice' => $this->wearAdvice(), 'forcedSwapCost' => 410_000, 'outlook' => $this->outlook(null)];

        $short = $this->line($this->inputs($base + ['cash' => 409_999]), 'parts');
        $enough = $this->line($this->inputs($base + ['cash' => 410_000]), 'parts');

        $this->assertSame('red', $short['tone']);
        $this->assertSame('amber', $enough['tone']);
    }

    public function testTrainingIsRecommendedWhenFreeCashCoversIt(): void
    {
        $line = $this->line($this->inputs(), 'training');

        $this->assertSame('Train Talent course', $line['answer']);
        $this->assertSame('$85k', $line['figure']);
        $this->assertSame('/cockpit#cockpit-training', $line['anchor']);
    }

    public function testNoTrainingPickIsNothingToDo(): void
    {
        $this->assertSame('Nothing to do', $this->line($this->inputs(['trainingPick' => null]), 'training')['answer']);
    }

    public function testPromoteSkipsTrainingWhenFreeCashDoesNotCoverIt(): void
    {
        $line = $this->line($this->inputs(['outlook' => $this->outlook(50_000)]), 'training');

        $this->assertSame('Skip Talent course training', $line['answer']);
        $this->assertSame('Free cash does not cover it', $line['reason']);
    }

    public function testStaySkipsTrainingWhenRepairsNeedTheMoney(): void
    {
        $in = $this->inputs([
            'objective' => $this->objective(SeasonObjective::STAY),
            'outlook' => $this->outlook(400_000),
            'forcedSwapCost' => 410_000,
        ]);

        $this->assertSame('Skip Talent course training', $this->line($in, 'training')['answer']);
    }

    public function testStayTrainsWhenRepairsAreCoveredToo(): void
    {
        $in = $this->inputs([
            'objective' => $this->objective(SeasonObjective::STAY),
            'outlook' => $this->outlook(500_000),
            'forcedSwapCost' => 410_000,
        ]);

        $this->assertSame('Train Talent course', $this->line($in, 'training')['answer']);
    }

    public function testUnknownOutlookJudgesTrainingAgainstTheBalance(): void
    {
        $unknown = $this->outlook(null);

        $enough = $this->line($this->inputs(['outlook' => $unknown, 'cash' => 90_000]), 'training');
        $short = $this->line($this->inputs(['outlook' => $unknown, 'cash' => 80_000]), 'training');

        $this->assertSame('Train Talent course', $enough['answer']);
        $this->assertSame('Your balance covers it; season costs unknown', $enough['reason']);
        $this->assertSame('Skip Talent course training', $short['answer']);
        $this->assertSame('Your balance does not cover it; season costs unknown', $short['reason']);
    }

    public function testKnownOutlookIgnoresTheBalance(): void
    {
        $in = $this->inputs(['outlook' => $this->outlook(5_000_000), 'cash' => 0]);

        $line = $this->line($in, 'training');

        $this->assertSame('Train Talent course', $line['answer']);
        $this->assertSame('Free cash covers it', $line['reason']);
    }

    public function testStayWithUnknownOutlookNeedsTheBalanceToCoverRepairsToo(): void
    {
        $base = [
            'outlook' => $this->outlook(null),
            'objective' => $this->objective(SeasonObjective::STAY),
            'forcedSwapCost' => 410_000,
        ];

        $enough = $this->line($this->inputs($base + ['cash' => 495_000]), 'training');
        $short = $this->line($this->inputs($base + ['cash' => 494_999]), 'training');

        $this->assertSame('Train Talent course', $enough['answer']);
        $this->assertSame('Your balance covers it and the forced repairs; season costs unknown', $enough['reason']);
        $this->assertSame('Skip Talent course training', $short['answer']);
        $this->assertSame('Stay: your balance must cover repairs first; season costs unknown', $short['reason']);
    }

    public function testUnknownOutlookCashLineSaysWhatSpendingIsCheckedAgainst(): void
    {
        $line = $this->line($this->inputs(['outlook' => $this->outlook(null)]), 'cash');

        $this->assertSame('Spending is checked against your balance until costs are known', $line['reason']);
    }

    /** A test's wear is only worth taking once the season it costs is planned. */
    public function testWithoutAPlanTestingIsNeverAdvised(): void
    {
        foreach ([$this->outlook(null), $this->outlook(50_000_000)] as $outlook) {
            $line = $this->line($this->inputs(['outlook' => $outlook, 'cash' => 50_000_000]), 'testing');

            $this->assertSame('Skip testing at Silverstone', $line['answer']);
            $this->assertSame("The season can't be planned yet, so its wear can't be weighed", $line['reason']);
            $this->assertNull($line['choice']['chosen']);
        }
    }

    public function testTestingFallsBackWhenTheTrackIsUnknown(): void
    {
        $do = ['testingChoice' => 'do', 'testingLaps' => 100];
        $noTrack = $this->line($this->inputs($do + ['testingTrack' => null]), 'testing');
        $noName = $this->line($this->inputs($do + [
            'testingTarget' => ['offset' => 1, 'season' => 'current', 'race' => 10, 'track_id' => null, 'track_name' => null, 'power' => 1, 'handling' => 1, 'acceleration' => 1],
        ]), 'testing');

        $this->assertSame('Test this week', $noTrack['answer']);
        $this->assertSame('Test at Silverstone', $noName['answer']);
        $this->assertSame('Your call; 100 laps counted in the wear, tunes for race 10', $noName['reason']);
    }

    public function testTestingClosedIsNothingToDo(): void
    {
        $this->assertSame('Nothing to do', $this->line($this->inputs(['testingGate' => $this->gate(TestingGate::CLOSED)]), 'testing')['answer']);
        $this->assertSame('Nothing to do', $this->line($this->inputs(['testingTarget' => null]), 'testing')['answer']);
    }

    public function testRiskPassesTheAdvisorNumbersThrough(): void
    {
        $line = $this->line($this->inputs(), 'risk');

        $this->assertSame('Overtake 40 · Defend 25', $line['answer']);
        $this->assertNull($line['anchor']);
    }

    public function testStayNoLongerLowersTheOvertakeRisk(): void
    {
        $in = $this->inputs(['objective' => $this->objective(SeasonObjective::STAY)]);

        $this->assertSame('Overtake 40 · Defend 25', $this->line($in, 'risk')['answer']);
    }

    /**
     * @param array<string, mixed> $risk
     */
    private function riskReason(array $risk): string
    {
        $risk += ['overtake' => 25, 'defend' => 25, 'needed' => 300, 'places' => null, 'usual' => null, 'factors' => []];

        return $this->line($this->inputs(['risk' => $risk]), 'risk')['reason'];
    }

    public function testAnEstimateSaysHowFarTheLearningIs(): void
    {
        $reason = $this->riskReason(['source' => 'estimate', 'races' => 120]);

        $this->assertSame('Estimate while the engineer learns: 120 of 300 races', $reason);
    }

    public function testAnEstimateWithEnoughRacesSaysTheRisksShowNothingYet(): void
    {
        $reason = $this->riskReason(['source' => 'estimate', 'races' => 480]);

        $this->assertSame('Estimate: 480 races do not yet show what the risks do', $reason);
    }

    public function testLearnedRisksSayWhatTheyAreWorthAgainstTheUsualPair(): void
    {
        $risk = ['overtake' => 25, 'defend' => 25, 'source' => 'learned', 'races' => 2656, 'places' => 0.88,
            'usual' => [10, 10]];

        $line = $this->line($this->inputs(['risk' => $risk + ['needed' => 300, 'factors' => []]]), 'risk');

        $this->assertSame('Overtake 25 · Defend 25', $line['answer']);
        $this->assertSame('Learned from 2,656 races: about +0.9 places against the usual 10/10', $line['reason']);
    }

    public function testLearnedRisksNameWhatAdjustedThem(): void
    {
        $reason = $this->riskReason(['source' => 'learned', 'races' => 2656, 'places' => 0.4, 'usual' => [10, 10],
            'factors' => ['weather']]);

        $this->assertSame(
            'Learned from 2,656 races, adjusted for a wet race: about +0.4 places against the usual 10/10',
            $reason,
        );
    }

    public function testSeveralAdjustmentsAreJoinedInWords(): void
    {
        $reason = $this->riskReason(['source' => 'learned', 'races' => 2656, 'places' => 1.2, 'usual' => [10, 10],
            'factors' => ['hard_track', 'aggressiveness']]);

        $this->assertSame(
            'Learned from 2,656 races, adjusted for a track that is hard to pass on and the driver\'s aggressiveness:'
                . ' about +1.2 places against the usual 10/10',
            $reason,
        );
    }

    public function testLearnedRisksWorthNothingExtraSayTheyMatchTheUsualPair(): void
    {
        $reason = $this->riskReason(['source' => 'learned', 'races' => 2656, 'places' => 0.04, 'usual' => [10, 10]]);

        $this->assertSame('Learned from 2,656 races: as good as the usual 10/10', $reason);
    }

    public function testRiskOmittedWithoutAdvice(): void
    {
        $keys = array_column(RaceEngineer::brief($this->inputs(['risk' => null])), 'key');

        $this->assertNotContains('risk', $keys);
    }

    public function testStaleWeatherHoldsRiskAndBoost(): void
    {
        $in = $this->inputs(['weatherStale' => true]);

        $this->assertSame('After you save the race setup', $this->line($in, 'risk')['answer']);
        $this->assertSame('After you save the race setup', $this->line($in, 'boost')['answer']);
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function boost(array $o = []): array
    {
        return $o + [
            'stints' => 3, 'litres' => 24, 'weighed' => true, 'most' => true, 'pace_known' => true,
            'hard_to_pass' => false, 'places' => 1.9, 'gain' => 290_000, 'cost' => 0, 'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function boostBlock(int $stints, string $why, ?string $part, int $gain, int $cost): array
    {
        return ['stints' => $stints, 'why' => $why, 'part' => $part, 'gain' => $gain, 'cost' => $cost];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function boostLines(): iterable
    {
        $all = 'Boost: 3 stints · +24 L';
        $one = ['stints' => 1, 'litres' => 8];
        $two = ['stints' => 2, 'litres' => 16];
        $none = ['stints' => 0, 'litres' => 0];

        yield 'all three without a plan' => [[], $all, 'About 1.9 places; no part reaches the limit'];
        yield 'all three free' => [
            ['most' => false], $all, 'About 1.9 places, and it buys no extra part this season',
        ];
        yield 'all three at a cost' => [
            ['cost' => 180_000], $all, 'About 1.9 places for $180k in parts brought forward',
        ];
        yield 'a part stops the second stint' => [
            $one + ['blocked' => self::boostBlock(2, 'part', 'Gearbox', 97_000, 0)],
            'Boost: 1 stint · +8 L',
            'A second stint takes Gearbox to 100 %',
        ];
        yield 'cash stops the third stint' => [
            $two + ['blocked' => self::boostBlock(3, 'cash', null, 97_000, 450_000)],
            'Boost: 2 stints · +16 L',
            'A third stint costs $450k in parts brought forward, more than the season can still pay',
        ];
        yield 'the third stint is not worth it' => [
            $two + ['blocked' => self::boostBlock(3, 'value', null, 97_000, 450_000)],
            'Boost: 2 stints · +16 L',
            'A third stint gains about $97k and costs $450k in parts brought forward',
        ];
        yield 'no stint is worth it' => [
            $none + ['blocked' => self::boostBlock(1, 'value', null, 33_000, 450_000)],
            'No boost',
            'Even one stint gains about $33k and costs $450k in parts brought forward',
        ];
        yield 'a part stops the first stint' => [
            $none + ['blocked' => self::boostBlock(1, 'part', 'Engine', 33_000, 0)],
            'No boost',
            'Even one stint takes Engine to 100 %',
        ];
        yield 'no pace figure' => [
            ['pace_known' => false, 'places' => 0.0, 'gain' => 0],
            $all,
            'No pace figure for this track; no part reaches the limit',
        ];
        yield 'no pace figure, planned' => [
            ['pace_known' => false, 'places' => 0.0, 'gain' => 0, 'most' => false],
            $all,
            'No pace figure for this track; it buys no extra part this season',
        ];
        yield 'no pace figure, at a cost' => [
            ['pace_known' => false, 'places' => 0.0, 'gain' => 0, 'cost' => 180_000],
            $all,
            'No pace figure for this track; it brings $180k in parts forward',
        ];
        yield 'wear unknown' => [
            ['weighed' => false], $all, 'Fuel for 3 stints; the wear is unknown, so it is not weighed',
        ];
        yield 'hard to pass, places' => [
            ['hard_to_pass' => true], $all, 'Hard to pass here: about 1.9 places; no part reaches the limit',
        ];
        yield 'hard to pass, at a cost' => [
            ['hard_to_pass' => true, 'cost' => 180_000],
            $all,
            'Hard to pass here: about 1.9 places for $180k in parts brought forward',
        ];
        yield 'hard to pass, value refusal' => [
            $two + ['hard_to_pass' => true, 'blocked' => self::boostBlock(3, 'value', null, 97_000, 450_000)],
            'Boost: 2 stints · +16 L',
            'Hard to pass here: a third stint gains about $97k and costs $450k in parts brought forward',
        ];
        yield 'hard to pass says nothing about a part limit' => [
            $one + ['hard_to_pass' => true, 'blocked' => self::boostBlock(2, 'part', 'Gearbox', 97_000, 0)],
            'Boost: 1 stint · +8 L',
            'A second stint takes Gearbox to 100 %',
        ];
        yield 'hard to pass says nothing without a pace figure' => [
            ['hard_to_pass' => true, 'pace_known' => false, 'places' => 0.0, 'gain' => 0],
            $all,
            'No pace figure for this track; no part reaches the limit',
        ];
    }

    /**
     * @param array<string, mixed> $advice
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('boostLines')]
    public function testBoostLineSaysHowManyStintsAndWhy(array $advice, string $answer, string $reason): void
    {
        $line = $this->line($this->inputs(['boost' => $this->boost($advice)]), 'boost');

        $this->assertSame($answer, $line['answer']);
        $this->assertSame($reason, $line['reason']);
        $this->assertSame(['label' => 'Laps in Strategy', 'href' => '/strategy'], $line['action']);
        $this->assertNull($line['anchor']);
    }

    public function testBoostOmittedWithoutAdvice(): void
    {
        $keys = array_column(RaceEngineer::brief($this->inputs(['boost' => null])), 'key');

        $this->assertNotContains('boost', $keys);
    }

    public function testCashWithoutAPlanKeepsTheP123aLine(): void
    {
        $line = $this->line($this->inputs(), 'cash');

        $this->assertSame('Cash covers the season', $line['answer']);
        $this->assertSame('$5M', $line['figure']);
    }

    public function testCardAnchorsPointAtTheCockpit(): void
    {
        $lines = RaceEngineer::brief($this->inputs());
        $anchors = [];
        foreach ($lines as $line) {
            if ($line['anchor'] === null) {
                continue;
            }
            $anchors[$line['key']] = $line['anchor'];
            $this->assertStringStartsWith('/', $line['anchor']);
        }
        $this->assertSame('/cockpit#cockpit-wear', $anchors['parts'] ?? null);
    }

    public function testStaffNudgeForPromote(): void
    {
        $staff = ['rank' => 27, 'of' => 30, 'own' => 41, 'band' => 'top', 'band_average' => 63, 'nudge' => true];
        $line = $this->line($this->inputs(['staffStanding' => $staff]), 'staff');

        $this->assertSame('Staff and facilities trail your group', $line['answer']);
        $this->assertSame('Staff OA 27th of 30; the top third averages 63, you have 41', $line['reason']);
        $this->assertSame('amber', $line['tone']);
        $this->assertNull($line['figure']);
        $this->assertNull($line['action']);
    }

    public function testStaffNudgeForStayNamesTheMiddleThird(): void
    {
        $staff = ['rank' => 21, 'of' => 30, 'own' => 50, 'band' => 'middle', 'band_average' => 58, 'nudge' => true];

        $this->assertSame(
            'Staff OA 21st of 30; the middle third averages 58, you have 50',
            $this->line($this->inputs(['staffStanding' => $staff]), 'staff')['reason'],
        );
    }

    public function testNoStaffLineWithoutANudge(): void
    {
        $staff = ['rank' => 3, 'of' => 30, 'own' => 70, 'band' => 'top', 'band_average' => 63, 'nudge' => false];
        $keys = static fn(EngineerInputs $in): array => array_column(RaceEngineer::brief($in), 'key');

        $this->assertNotContains('staff', $keys($this->inputs(['staffStanding' => $staff])));
        $this->assertNotContains('staff', $keys($this->inputs()));
    }

    public function testNoLineClaimsAGain(): void
    {
        foreach ([SeasonObjective::PROMOTE, SeasonObjective::STAY] as $objective) {
            $in = $this->inputs([
                'objective' => $this->objective($objective),
                'pushAdvice' => CarWearPlannerService::ADVICE_PUSH,
                'wearAdvice' => $this->wearAdvice(),
                'forcedSwapCost' => 410_000,
                'currentCtr' => 60,
            ]);

            foreach (RaceEngineer::brief($in) as $line) {
                $text = $line['answer'] . ' ' . $line['reason'];
                $this->assertDoesNotMatchRegularExpression('/gain|\+\s*\d*\s*places?/i', $text, $line['key']);
            }
        }
    }

    /**
     * @param list<array{part: string, wear: int}> $blocking
     */
    private function gate(string $state, array $blocking = []): TestingGate
    {
        return new TestingGate($state, $blocking);
    }

    /**
     * @return list<array{part: string, wear: int}>
     */
    private function brakesAndEngine(): array
    {
        return [['part' => 'Brakes', 'wear' => 92], ['part' => 'Engine', 'wear' => 95]];
    }

    public function testRookieTestingLineHasNoButtons(): void
    {
        $line = $this->line($this->inputs(['testingGate' => $this->gate(TestingGate::ROOKIE)]), 'testing');

        $this->assertSame('No testing in Rookie', $line['answer']);
        $this->assertSame("Testing doesn't pay in Rookie", $line['reason']);
        $this->assertArrayNotHasKey('choice', $line);
    }

    public function testBlockedLineNamesEveryPart(): void
    {
        $in = $this->inputs(['testingGate' => $this->gate(TestingGate::BLOCKED, $this->brakesAndEngine())]);
        $line = $this->line($in, 'testing');

        $this->assertSame('Testing blocked', $line['answer']);
        $this->assertSame('Brakes at 92 %, Engine at 95 %; GPRO allows no testing above 90 %', $line['reason']);
        $this->assertArrayNotHasKey('choice', $line);
    }

    public function testDoWithoutAPlanCountsItsLapsInTheWear(): void
    {
        $line = $this->line($this->inputs(['testingChoice' => 'do', 'testingLaps' => 60]), 'testing');

        $this->assertSame('Test at Silverstone', $line['answer']);
        $this->assertSame('Your call; 60 laps counted in the wear, tunes for Monza (race 10)', $line['reason']);
        $this->assertSame('ink', $line['tone']);
    }

    public function testDoWithoutAPlanFlagsABalanceThatDoesNotCoverIt(): void
    {
        $short = $this->line($this->inputs(['outlook' => $this->outlook(100_000), 'testingChoice' => 'do']), 'testing');

        $this->assertSame('Test at Silverstone', $short['answer']);
        $this->assertSame("Your call; your balance doesn't cover it", $short['reason']);
        $this->assertSame('amber', $short['tone']);
    }

    public function testNoChoiceLinesCarryAChoiceKeyWithNullChosen(): void
    {
        $in = $this->inputs(['season' => 87, 'race' => 9]);
        $done = $this->inputs(['tested' => true, 'driverTrained' => true]);

        $this->assertSame(
            ['item' => 'training', 'chosen' => null, 'season' => 87, 'race' => 9],
            $this->line($in, 'training')['choice'],
        );
        $this->assertSame(
            ['item' => 'testing', 'chosen' => null, 'season' => 87, 'race' => 9],
            $this->line($in, 'testing')['choice'],
        );
        $this->assertArrayNotHasKey('choice', $this->line($done, 'training'));
        $this->assertArrayNotHasKey('choice', $this->line($done, 'testing'));
        $this->assertArrayNotHasKey('choice', $this->line($this->inputs(['testingGate' => $this->gate(TestingGate::CLOSED)]), 'testing'));
        $this->assertArrayNotHasKey('choice', $this->line($this->inputs(['trainingPick' => null]), 'training'));
        $this->assertArrayNotHasKey('choice', $this->line($in, 'parts'));
    }

    public function testNoLapsNoteWhereTheCockpitAlreadyCountsNone(): void
    {
        $blocked = $this->gate(TestingGate::BLOCKED, [['part' => 'Brakes', 'wear' => 92]]);
        $updated = $this->line(
            $this->inputs(['testingGate' => $blocked, 'testingLaps' => 100, 'carUpdated' => true]),
            'testing',
        );
        $rookie = $this->line(
            $this->inputs(['testingGate' => $this->gate(TestingGate::ROOKIE), 'testingLaps' => 100]),
            'testing',
        );

        $this->assertSame('Brakes at 92 %; GPRO allows no testing above 90 %', $updated['reason']);
        $this->assertSame("Testing doesn't pay in Rookie", $rookie['reason']);
    }

    /**
     * A Brakes quote: 100 % on lap 48 of 60, about 13 laps of smoke and a 27 % chance it breaks.
     *
     * @param array<string, mixed> $o
     * @return array{risk: SmokeRisk, start: float, price: ?array{time: int, break: int, total: int}, cost: ?int}
     */
    private function smokeQuote(array $o = []): array
    {
        /** @var array{risk: SmokeRisk, start: float, price: ?array{time: int, break: int, total: int}, cost: ?int} $quote */
        $quote = $o + [
            'risk' => SmokeRisk::for(80, 25, 60),
            'start' => 80.0,
            'price' => ['time' => 1_950_000, 'break' => 1_200_000, 'total' => 3_150_000],
            'cost' => null,
        ];

        return $quote;
    }

    /**
     * Forced swaps the money misses by -$left (or clears by $left), and the quotes for the parts that would smoke.
     *
     * @param array<string, array<string, mixed>> $quotes part => quote overrides
     * @param list<array{part: string, cost: int}> $forced
     * @param array<string, mixed> $o
     */
    private function smoking(
        array $quotes,
        int $left = 600_000,
        array $forced = [['part' => 'Brakes', 'cost' => 1_200_000]],
        array $o = [],
    ): EngineerInputs {
        $cost = array_sum(array_column($forced, 'cost'));
        $in = $this->inputs($o + [
            'outlook' => $this->outlook($cost + $left),
            'wearAdvice' => ['swap' => $forced, 'risky' => [], 'watch' => [], 'headline' => 'x'],
            'forcedSwapCost' => $cost,
        ]);
        $costs = array_column($forced, 'cost', 'part');

        return $in->withSmoke(array_map(
            fn (string $part): array => $this->smokeQuote($quotes[$part] + ['cost' => $costs[$part] ?? null]),
            array_combine(array_keys($quotes), array_keys($quotes)),
        ));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function lines(EngineerInputs $in): array
    {
        return array_column(RaceEngineer::brief($in), null, 'key');
    }

    public function testWithoutEitherGroundThePartIsSwappedAndItsSmokeQuoted(): void
    {
        $in = $this->smoking(['Brakes' => []]);
        $lines = $this->lines($in);

        $this->assertArrayNotHasKey('smoke', $lines);
        $this->assertSame('Swap Brakes', $lines['parts']['answer']);
        $this->assertSame('Reaches 100 % on lap 48 of 60: smokes about 13 laps', $lines['parts']['reason']);
        $this->assertSame('$1.2M', $lines['parts']['figure']);
        $this->assertSame('amber', $lines['parts']['tone']);
    }

    public function testALikelyBreakIsNeverLetSmokeAndTurnsThePartsLineRed(): void
    {
        $in = $this->smoking(['Brakes' => ['risk' => SmokeRisk::for(59, 60, 60), 'start' => 59.0]], -500_000);
        $lines = $this->lines($in);

        $this->assertArrayNotHasKey('smoke', $lines);
        $this->assertSame('Reaches 100 % on lap 41 of 60: likely to break and retire', $lines['parts']['reason']);
        $this->assertSame('red', $lines['parts']['tone']);
    }

    public function testAnUnpricedSmokeIsNotOffered(): void
    {
        $this->assertArrayNotHasKey('smoke', $this->lines($this->smoking(['Brakes' => ['price' => null]], -500_000)));
    }

    /** Waiting a race for a free swap frees nothing. */
    public function testAPartWhoseSwapIsFreeIsNeverLetSmoke(): void
    {
        $forced = [['part' => 'Brakes', 'cost' => 0], ['part' => 'Engine', 'cost' => 900_000]];
        $lines = $this->lines($this->smoking(['Brakes' => []], -500_000, $forced));

        $this->assertArrayNotHasKey('smoke', $lines);
        $this->assertSame('Swap Brakes, Engine', $lines['parts']['answer']);
    }

    public function testAnUpdatedCarQuotesItsStuckSmokers(): void
    {
        $in = $this->smoking(['Brakes' => []], -500_000, [], ['carUpdated' => true, 'stuckSmoke' => ['Brakes']]);
        $lines = $this->lines($in);

        $this->assertArrayNotHasKey('smoke', $lines);
        $this->assertSame('Car updated', $lines['parts']['answer']);
        $this->assertSame(
            'Brakes reaches 100 % on lap 48 of 60: smokes about 13 laps; no more changes until the next race',
            $lines['parts']['reason'],
        );
        $this->assertSame('amber', $lines['parts']['tone']);

        $early = $this->smoking(
            ['Brakes' => ['risk' => SmokeRisk::for(100, 10, 60)]],
            0,
            [],
            ['carUpdated' => true, 'stuckSmoke' => ['Brakes']],
        );
        $this->assertSame(
            'Brakes reaches 100 % on lap 1 of 60: likely to break and retire; no more changes until the next race',
            $this->line($early, 'parts')['reason'],
        );
        $this->assertSame('red', $this->line($early, 'parts')['tone']);
    }

    public function testAnUpdatedCarWithAnUnquotedStuckPartFallsBack(): void
    {
        $in = $this->smoking(['Brakes' => []], 0, [], ['carUpdated' => true, 'stuckSmoke' => ['Brakes', 'Engine']]);

        $this->assertSame(
            'Brakes, Engine reach 100 % this race: expect smoke and lost time, and a retirement if it comes early; '
                . 'no more changes until the next race',
            $this->line($in, 'parts')['reason'],
        );
        $this->assertSame('amber', $this->line($in, 'parts')['tone']);
    }

    public function testShortCashLetsTheLateSmokerSmokeAndSwapsTheEarlyOne(): void
    {
        $in = $this->smoking(
            ['Brakes' => [], 'Engine' => ['risk' => SmokeRisk::for(100, 10, 60), 'start' => 100.0]],
            -500_000,
            [['part' => 'Brakes', 'cost' => 1_200_000], ['part' => 'Engine', 'cost' => 900_000]],
        );
        $lines = $this->lines($in);

        $this->assertSame('Let the Brakes smoke this race', $lines['smoke']['answer']);
        $this->assertSame('Swap Engine', $lines['parts']['answer']);
        $this->assertSame('Reaches 100 % on lap 1 of 60: likely to break and retire', $lines['parts']['reason']);
        $this->assertSame('$900k', $lines['parts']['figure']);
        $this->assertSame('red', $lines['parts']['tone']);
        $this->assertSame(['parts', 'smoke'], array_values(array_intersect(array_keys($lines), ['parts', 'smoke'])));
    }

    public function testCashPicksTheLeastLikelyBreakFirstAndStopsOnceTheShortfallIsFreed(): void
    {
        $in = $this->smoking(
            ['Brakes' => [], 'Gearbox' => ['risk' => SmokeRisk::for(75, 25, 60), 'start' => 75.0]],
            -500_000,
            [['part' => 'Brakes', 'cost' => 1_200_000], ['part' => 'Gearbox', 'cost' => 800_000]],
        );
        $lines = $this->lines($in);

        $this->assertSame('Let the Gearbox smoke this race', $lines['smoke']['answer']);
        $this->assertSame('frees $800k this race', $lines['smoke']['figure']);
        $this->assertSame('Swap Brakes', $lines['parts']['answer']);
        $this->assertSame('$1.2M', $lines['parts']['figure']);
    }

    public function testWithoutAPlanTheBalanceAndTheSwapPriceDecide(): void
    {
        $brakes = ['part' => 'Brakes', 'level' => 3, 'start' => 80, 'est' => 25.0, 'end' => 105.0];
        $o = [
            'outlook' => $this->outlook(null),
            'cash' => 400_000,
            'forcedSwapCost' => 1_200_000,
            'wearAdvice' => ['swap' => [$brakes], 'risky' => [], 'watch' => [], 'headline' => 'x'],
        ];
        $priced = $this->inputs($o)->withSmoke(['Brakes' => $this->smokeQuote(['cost' => 1_200_000])]);
        $unpriced = $this->inputs($o)->withSmoke(['Brakes' => $this->smokeQuote()]);

        $this->assertSame('Let the Brakes smoke this race', $this->line($priced, 'smoke')['answer']);
        $this->assertSame('frees $1.2M this race', $this->line($priced, 'smoke')['figure']);
        $this->assertArrayNotHasKey('parts', $this->lines($priced));
        $this->assertArrayNotHasKey('smoke', $this->lines($unpriced));
        $this->assertSame('red', $this->line($unpriced, 'parts')['tone']);
        $this->assertSame('Reaches 100 % on lap 48 of 60: smokes about 13 laps', $this->line($unpriced, 'parts')['reason']);
    }

    public function testSeveralSmokersAreNamedWithATailEach(): void
    {
        $in = $this->smoking(
            [
                'Brakes' => [],
                'Gearbox' => ['risk' => SmokeRisk::for(75, 25, 60), 'start' => 75.0],
            ],
            -1_500_000,
            [['part' => 'Brakes', 'cost' => 1_200_000], ['part' => 'Gearbox', 'cost' => 800_000]],
        );
        $smoke = $this->line($in, 'smoke');

        $this->assertSame('Let the Brakes and Gearbox smoke this race', $smoke['answer']);
        $this->assertSame('frees $2M this race', $smoke['figure']);
        $this->assertSame(
            'Brakes reaches 100 % on lap 48 of 60: about 13 laps of smoke (~$2M in places), 27 % chance it breaks; '
                . 'Gearbox reaches 100 % on lap 60 of 60: about 1 lap of smoke (~$2M in places), too short to '
                . 'break; a break halves the race money and upsets sponsors; replace the Brakes next race; '
                . 'replace the Gearbox next race',
            $smoke['reason'],
        );
    }

    public function testASmokeTooShortToBreakSaysSo(): void
    {
        $gearbox = ['risk' => SmokeRisk::for(75, 25, 60), 'start' => 75.0];
        $alone = $this->smoking(['Gearbox' => $gearbox], -500_000, [['part' => 'Gearbox', 'cost' => 800_000]]);

        $this->assertSame(
            'Reaches 100 % on lap 60 of 60: about 1 lap of smoke (~$2M in places); too short to break; '
                . 'replace it next race',
            $this->line($alone, 'smoke')['reason'],
        );
    }

    public function testSeveralSmokersKeepTheBreakClauseUnlessNoneCanBreak(): void
    {
        $replaced = [['part' => 'Brakes', 'cost' => 1_200_000], ['part' => 'Gearbox', 'cost' => 800_000]];
        $gearbox = ['risk' => SmokeRisk::for(75, 25, 60), 'start' => 75.0];
        $mixed = $this->smoking(['Brakes' => [], 'Gearbox' => $gearbox], -2_500_000, $replaced);
        $short = $this->smoking(
            ['Brakes' => $gearbox, 'Gearbox' => $gearbox],
            -2_500_000,
            $replaced,
        );

        $this->assertSame(
            'Brakes reaches 100 % on lap 48 of 60: about 13 laps of smoke (~$2M in places), 27 % chance it breaks; '
                . 'Gearbox reaches 100 % on lap 60 of 60: about 1 lap of smoke (~$2M in places), too short to break; '
                . 'a break halves the race money and upsets sponsors; replace the Brakes next race; '
                . 'replace the Gearbox next race',
            $this->line($mixed, 'smoke')['reason'],
        );
        $this->assertSame(
            'Brakes reaches 100 % on lap 60 of 60: about 1 lap of smoke (~$2M in places), too short to break; '
                . 'Gearbox reaches 100 % on lap 60 of 60: about 1 lap of smoke (~$2M in places), too short to break; '
                . 'replace the Brakes next race; replace the Gearbox next race',
            $this->line($short, 'smoke')['reason'],
        );
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function advice(array $o = []): array
    {
        return $o + [
            'verdict' => 'keep',
            'reason' => 'none',
            'urgent' => false,
            'current' => [
                'name' => 'Ana Silva', 'rating' => 80.0, 'oa' => 150, 'age' => 30, 'salary' => 1_000_000,
                'races_left' => 6, 'retiring' => false, 'renew_fee' => null, 'renew_salary' => null,
                'extension_blocked' => false,
            ],
            'over_cap' => false,
            'cap' => 160,
            'group_average' => 1_200_000,
            'extension' => null,
            'shortlist' => [],
            'out' => [
                'retiring' => 0, 'cap' => 0, 'age' => 0, 'offers' => 0, 'salary_average' => 0, 'salary_plan' => 0,
                'switch_cost' => 0,
            ],
            'top_out' => null,
            'ranked' => true,
            'market_known' => true,
            'finances_known' => true,
        ];
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function candidate(array $o = []): array
    {
        return $o + [
            'id' => 7, 'name' => 'Bo Costa', 'rating' => 90.0, 'gain' => 7.4, 'oa' => 155, 'age' => 27,
            'salary' => 1_300_000, 'fee' => 400_000, 'favourites' => 0, 'one_off' => 400_000, 'fits' => 'plan',
            'cut' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extension(bool $exact = true): array
    {
        return ['fee' => 2_000_000, 'salary' => 1_100_000, 'exact' => $exact, 'fits' => true];
    }

    /**
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private function racesLeft(int $races, array $current = []): array
    {
        $base = $this->advice()['current'];
        assert(is_array($base));

        return ['current' => ['races_left' => $races] + $current + $base];
    }

    /**
     * @param array<string, mixed> $advice
     */
    private function assertDriverLine(array $advice, string $answer, ?string $figure, string $reason, string $tone): void
    {
        $line = RaceEngineer::driverLine($advice);

        $this->assertSame('driver', $line['key']);
        $this->assertSame($answer, $line['answer']);
        $this->assertSame($figure, $line['figure']);
        $this->assertSame($reason, $line['reason']);
        $this->assertSame($tone, $line['tone']);
        $this->assertSame('/engineer#engineer-driver', $line['anchor']);
        $this->assertSame('season', $line['step']);
        $this->assertNull($line['action']);
    }

    public function testKeepWhenNothingBeatsHim(): void
    {
        $this->assertDriverLine(
            $this->advice(),
            'Keep Ana Silva',
            '6 races left',
            'No clearly better driver you can afford',
            'ink',
        );
    }

    public function testKeepOverTheCapCannotBeExtended(): void
    {
        $this->assertDriverLine(
            $this->advice(['reason' => 'over_cap', 'over_cap' => true] + $this->racesLeft(4)),
            'Keep Ana Silva',
            '4 races left',
            'Over the 160 cap: cannot be extended, contract ends in 4 races',
            'amber',
        );
    }

    public function testKeepWithNoExtensionOffered(): void
    {
        $this->assertDriverLine(
            $this->advice(['reason' => 'no_extension']),
            'Keep Ana Silva',
            '6 races left',
            'GPRO offers no extension now',
            'ink',
        );
    }

    public function testKeepARetiringDriverToSeasonEnd(): void
    {
        $this->assertDriverLine(
            $this->advice(['reason' => 'retiring_later']),
            'Keep Ana Silva',
            '6 races left',
            'Retires at the end of the season',
            'amber',
        );
    }

    public function testOneRaceLeftIsSingular(): void
    {
        $this->assertDriverLine(
            $this->advice($this->racesLeft(1)),
            'Keep Ana Silva',
            '1 race left',
            'No clearly better driver you can afford',
            'ink',
        );
        $this->assertDriverLine(
            $this->advice(['reason' => 'over_cap', 'over_cap' => true] + $this->racesLeft(1)),
            'Keep Ana Silva',
            '1 race left',
            'Over the 160 cap: cannot be extended, contract ends in 1 race',
            'amber',
        );
    }

    public function testExtendWhenTheContractIsRunningOut(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'extend', 'reason' => 'contract', 'extension' => $this->extension()]
                + $this->racesLeft(4)),
            'Extend Ana Silva by 17 races',
            '$2M + $1.1M a race',
            '4 races left on his contract',
            'amber',
        );
    }

    public function testAnUrgentExtensionIsRedAndSaysLastChance(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'extend', 'reason' => 'contract', 'urgent' => true,
                'extension' => $this->extension()] + $this->racesLeft(2)),
            'Extend Ana Silva by 17 races',
            '$2M + $1.1M a race',
            'Last chance: 2 races left',
            'red',
        );
        $this->assertSame(
            'Last chance: 1 race left',
            RaceEngineer::driverLine($this->advice(['verdict' => 'extend', 'reason' => 'contract', 'urgent' => true,
                'extension' => $this->extension()] + $this->racesLeft(1)))['reason'],
        );
    }

    public function testAnUrgentExtensionAtNoRacesLeftSaysTheContractHasRunOut(): void
    {
        $this->assertSame(
            'Last chance: his contract has run out',
            RaceEngineer::driverLine($this->advice(['verdict' => 'extend', 'reason' => 'contract', 'urgent' => true,
                'extension' => $this->extension()] + $this->racesLeft(0)))['reason'],
        );
    }

    public function testAnExtensionThatDoesNotFitTheBudgetIsRed(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'extend', 'reason' => 'extension_budget_short',
                'extension' => $this->extension()]),
            'Extend Ana Silva by 17 races',
            '$2M + $1.1M a race',
            'Budget short: no race without a driver',
            'red',
        );
    }

    public function testAnEstimatedExtensionSaysAbout(): void
    {
        $line = RaceEngineer::driverLine($this->advice(['verdict' => 'extend', 'reason' => 'contract',
            'extension' => $this->extension(false)]));

        $this->assertSame('about $2M + $1.1M a race', $line['figure']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function replaceReasons(): iterable
    {
        yield 'leaving_cap' => ['leaving_cap', 'Over the 160 cap: he leaves in 3 races'];
        yield 'leaving_retiring' => ['leaving_retiring', 'He retires at the end of the season'];
        yield 'better' => ['better', 'Scores 7.4 points higher than Ana Silva'];
        yield 'extension_over_budget' => ['extension_over_budget', 'His extension does not fit the plan'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('replaceReasons')]
    public function testReplaceNamesTheOutgoingAndTheIncomingDriver(string $reason, string $text): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'replace', 'reason' => $reason, 'shortlist' => [$this->candidate()]]
                + $this->racesLeft(3)),
            'Replace Ana Silva with Bo Costa',
            '$1.3M a race',
            $text,
            'amber',
        );
    }

    public function testABetterPickUnderTheSwitchGainStillPrintsItsOwnGain(): void
    {
        $line = RaceEngineer::driverLine($this->advice(['verdict' => 'replace', 'reason' => 'better',
            'shortlist' => [$this->candidate(['gain' => 4.2]), $this->candidate(['name' => 'Second', 'gain' => 5.0])]]));

        $this->assertSame('Replace Ana Silva with Bo Costa', $line['answer']);
        $this->assertSame('Scores 4.2 points higher than Ana Silva', $line['reason']);
    }

    public function testLeavingTheCapWithOneRaceLeftIsSingular(): void
    {
        $line = RaceEngineer::driverLine($this->advice(['verdict' => 'replace', 'reason' => 'leaving_cap',
            'shortlist' => [$this->candidate()]] + $this->racesLeft(1)));

        $this->assertSame('Over the 160 cap: he leaves in 1 race', $line['reason']);
    }

    public function testHireSignsTheTopPickWhenThereIsNoDriver(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'hire', 'reason' => 'no_driver', 'current' => null,
                'shortlist' => [$this->candidate(), $this->candidate(['name' => 'Second'])]]),
            'Sign Bo Costa',
            '$1.3M a race',
            'No driver under contract',
            'amber',
        );
    }

    public function testAnEmptyShortlistOnReplaceIsAmber(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'replace', 'reason' => 'leaving_cap', 'top_out' => 'cap']),
            'No driver passes your rules',
            null,
            "Most are over your division's cap",
            'amber',
        );
    }

    public function testAnEmptyShortlistOnHireIsRed(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'hire', 'reason' => 'no_driver', 'current' => null, 'top_out' => 'retiring']),
            'No driver passes your rules',
            null,
            'Most are retiring',
            'red',
        );
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function topOuts(): iterable
    {
        yield 'retiring' => ['retiring', 'Most are retiring'];
        yield 'cap' => ['cap', "Most are over your division's cap"];
        yield 'age' => ['age', 'Most are 35 or older'];
        yield 'offers' => ['offers', 'Most already have offers'];
        yield 'salary_average' => ['salary_average', "Most cost more than your group's average"];
        yield 'salary_plan' => ['salary_plan', "Most salaries don't fit the plan"];
        yield 'switch_cost' => ['switch_cost', 'Most cost too much to sign'];
        yield 'nobody' => [null, 'The market has nobody for your division'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('topOuts')]
    public function testAnEmptyShortlistSaysWhatMostCandidatesFailed(?string $topOut, string $reason): void
    {
        $line = RaceEngineer::driverLine($this->advice(['verdict' => 'replace', 'reason' => 'better',
            'top_out' => $topOut]));

        $this->assertSame($reason, $line['reason']);
    }

    public function testAnUnknownMarketNeedsRecruitmentOpenedOnReplaceOrHire(): void
    {
        foreach (['replace', 'hire'] as $verdict) {
            $this->assertDriverLine(
                $this->advice(['verdict' => $verdict, 'reason' => 'better', 'market_known' => false,
                    'ranked' => false, 'shortlist' => [$this->candidate()]]),
                'Driver market unavailable',
                null,
                'Open Recruitment to retry',
                'amber',
            );
        }
    }

    public function testAnUnknownMarketLeavesKeepAndExtendAlone(): void
    {
        $this->assertSame(
            'Keep Ana Silva',
            RaceEngineer::driverLine($this->advice(['market_known' => false, 'ranked' => false]))['answer'],
        );
        $this->assertSame(
            'Extend Ana Silva by 17 races',
            RaceEngineer::driverLine($this->advice(['verdict' => 'extend', 'reason' => 'contract',
                'extension' => $this->extension(), 'market_known' => false, 'ranked' => false]))['answer'],
        );
    }

    public function testNoBaselineSaysTheDriversAreNotRanked(): void
    {
        $this->assertDriverLine(
            $this->advice(['ranked' => false]),
            'Keep Ana Silva',
            '6 races left',
            'No division baseline: drivers not ranked',
            'ink',
        );
    }

    public function testAnUnknownMarketKeepSaysNobodyWasCompared(): void
    {
        $this->assertDriverLine(
            $this->advice(['market_known' => false, 'ranked' => false]),
            'Keep Ana Silva',
            '6 races left',
            'Driver market unavailable: nobody was compared',
            'ink',
        );
    }

    public function testASpecificKeepReasonKeepsItsSuffix(): void
    {
        $this->assertSame(
            'Over the 160 cap: cannot be extended, contract ends in 4 races; no division baseline, drivers not ranked',
            RaceEngineer::driverLine($this->advice(['reason' => 'over_cap', 'over_cap' => true, 'ranked' => false]
                + $this->racesLeft(4)))['reason'],
        );
        $this->assertSame(
            'GPRO offers no extension now',
            RaceEngineer::driverLine($this->advice(['reason' => 'no_extension', 'market_known' => false,
                'ranked' => false]))['reason'],
        );
    }

    public function testHireOrReplaceWithoutARankingSaysSoInsteadOfBlamingTheMarket(): void
    {
        $this->assertDriverLine(
            $this->advice(['verdict' => 'hire', 'reason' => 'no_driver', 'current' => null, 'ranked' => false,
                'finances_known' => false]),
            'Sign a driver',
            null,
            'No division baseline: drivers not ranked',
            'red',
        );
        $this->assertDriverLine(
            $this->advice(['verdict' => 'replace', 'reason' => 'leaving_cap', 'over_cap' => true, 'ranked' => false]
                + $this->racesLeft(3)),
            'Replace Ana Silva',
            null,
            'No division baseline: drivers not ranked',
            'amber',
        );
    }

    public function testUnknownFinancesAreSaidOnReplaceHireAndExtend(): void
    {
        $replace = RaceEngineer::driverLine($this->advice(['verdict' => 'replace', 'reason' => 'better',
            'finances_known' => false, 'shortlist' => [$this->candidate()]]));
        $hire = RaceEngineer::driverLine($this->advice(['verdict' => 'hire', 'reason' => 'no_driver',
            'current' => null, 'finances_known' => false, 'shortlist' => [$this->candidate()]]));
        $extend = RaceEngineer::driverLine($this->advice(['verdict' => 'extend', 'reason' => 'contract',
            'finances_known' => false, 'extension' => $this->extension()] + $this->racesLeft(4)));
        $keep = RaceEngineer::driverLine($this->advice(['finances_known' => false]));

        $this->assertSame('Scores 7.4 points higher than Ana Silva; finances unknown', $replace['reason']);
        $this->assertSame('No driver under contract; finances unknown', $hire['reason']);
        $this->assertSame('4 races left on his contract; finances unknown', $extend['reason']);
        $this->assertSame('No clearly better driver you can afford', $keep['reason']);
    }

    public function testTheDriverLineFollowsTheTyreLine(): void
    {
        $in = $this->inputs(['tyreAdvice' => $this->tyreAdvice(), 'division' => 'Pro'])
            ->withDriverAdvice($this->advice());

        $keys = array_column(RaceEngineer::brief($in), 'key');

        $this->assertSame(['objective', 'tyres', 'driver'], array_slice($keys, 0, 3));
    }

    public function testTheDriverLineFollowsTheObjectiveWithoutATyreLine(): void
    {
        $keys = array_column(RaceEngineer::brief($this->inputs()->withDriverAdvice($this->advice())), 'key');

        $this->assertSame(['objective', 'driver'], array_slice($keys, 0, 2));
    }

    public function testNoDriverAdviceMeansNoDriverLine(): void
    {
        $this->assertNotContains('driver', array_column(RaceEngineer::brief($this->inputs()), 'key'));
    }

    public function testASeasonOverBriefHasNoDriverLine(): void
    {
        $over = $this->objective(null, ['over' => true, 'reasons' => []]);

        $lines = RaceEngineer::brief($this->inputs(['objective' => $over])->withDriverAdvice($this->advice()));

        $this->assertSame(['objective'], array_column($lines, 'key'));
    }

    /**
     * @param array<string, mixed> $o
     */
    private function onUnknownTrack(array $o = []): EngineerInputs
    {
        return $this->inputs($o + [
            'unknownTrack' => 'Hanoi',
            'carWear' => ['Engine' => 77, 'Chassis' => 97, 'Front Wing' => 94, 'Sidepods' => 92, 'Gearbox' => 94],
            'ctrCeiling' => null,
            'risk' => null,
            'boost' => null,
        ]);
    }

    public function testOnAnUnknownTrackThePartsLineSaysTheWearIsUnknownAndNamesTheMostWornParts(): void
    {
        $parts = $this->line($this->onUnknownTrack(), 'parts');

        self::assertSame('No wear figures for Hanoi', $parts['answer']);
        self::assertSame('Check the swaps yourself; most worn: Chassis 97 %, Front Wing 94 %, Gearbox 94 %', $parts['reason']);
        self::assertSame('amber', $parts['tone']);
        self::assertNull($parts['anchor']);
    }

    public function testOnAnUnknownTrackWithoutCarWearThePartsLineStillSaysCheckTheSwaps(): void
    {
        $parts = $this->line($this->onUnknownTrack(['carWear' => []]), 'parts');

        self::assertSame('Check the swaps yourself', $parts['reason']);
    }

    public function testOnAnUnknownTrackAnUpdatedCarKeepsTheUpdatedLine(): void
    {
        $known = $this->line($this->inputs(['carUpdated' => true]), 'parts');
        $unknown = $this->line($this->onUnknownTrack(['carUpdated' => true]), 'parts');

        self::assertSame($known['answer'], $unknown['answer']);
    }

    public function testOnAnUnknownTrackTheRaceStepSaysWhyItHasNoSettings(): void
    {
        $in = $this->onUnknownTrack();
        $ctr = $this->line($in, 'ctr');

        self::assertSame('No race settings for Hanoi', $ctr['answer']);
        self::assertSame("CTR, risks and boost need the track's figures", $ctr['reason']);
        self::assertSame('amber', $ctr['tone']);
        self::assertNull($ctr['action']);
        self::assertSame(['ctr'], array_values(array_intersect(
            array_column(RaceEngineer::brief($in), 'key'),
            ['ctr', 'risk', 'boost'],
        )));
    }
}
