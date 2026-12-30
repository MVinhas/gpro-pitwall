<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\CarWearService;
use App\Service\PartSwapAdvisorService;
use App\Service\PartUpgradeAdvisorService;
use App\Service\PhaMatchService;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartSwapAdvisorService::class)]
final class PartSwapAdvisorServiceTest extends TestCase
{
    private PartSwapAdvisorService $svc;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $carWear = new CarWearService($pdo, [
            'driver_wear_factors' => ['concentration' => 1.0, 'talent' => 1.0, 'experience' => 1.0],
            'part_level_factors'  => [
                1 => 1.02, 2 => 1.018, 3 => 1.016, 4 => 1.014,
                5 => 1.012, 6 => 1.01, 7 => 1.008, 8 => 1.006, 9 => 1.004,
            ],
        ]);
        $pha = new PhaMatchService();
        $upgrade = new PartUpgradeAdvisorService($pha, [
            'Engine'    => ['power' => 6, 'handling' => 0, 'acceleration' => 2],
            'Gearbox'   => ['power' => 3, 'handling' => 1, 'acceleration' => 5],
        ]);
        $this->svc = new PartSwapAdvisorService($carWear, $pha, $upgrade);
    }

    /**
     * @param list<array{level: int, wear: int, cost: int, action: int}> $opts
     * @return array<string, mixed>
     */
    private function carData(array $opts): array
    {
        $options = [];
        foreach ($opts as $o) {
            $options[] = [
                'value'    => ['value' => $o['action'], 'cost' => $o['cost']],
                'newLvl'   => (string) $o['level'],
                'newWear'  => (string) $o['wear'],
                'disabled' => 'false',
                'text'     => '',
            ];
        }
        return ['engineOptions' => $options];
    }

    /**
     * @return list<array{part: string, level: int, start: int, est: float, end: float}>
     */
    private function flaggedEngine(int $level = 6, int $start = 95, float $end = 100.0): array
    {
        return [['part' => 'Engine', 'level' => $level, 'start' => $start, 'est' => $end - $start, 'end' => $end]];
    }

    /**
     * @return array<string, array{level: int, start: int, est: float, end: float, track_base: float}>
     */
    private function wearParts(float $trackBase = 5.0, int $level = 6, int $start = 95, float $end = 100.0): array
    {
        return ['Engine' => [
            'level' => $level, 'start' => $start, 'est' => $end - $start, 'end' => $end, 'track_base' => $trackBase,
        ]];
    }

    /**
     * @param list<array<string, mixed>> $options
     * @return list<int>
     */
    private function levels(array $options): array
    {
        return array_values(array_map(static fn(array $o): int => (int) $o['level'], $options));
    }

    /**
     * @param list<array<string, mixed>> $options
     * @return array<string, mixed>
     */
    private function atLevel(array $options, int $level): array
    {
        foreach ($options as $o) {
            if ($o['level'] === $level) {
                return $o;
            }
        }
        self::fail('No replacement option at level ' . $level);
    }

    public function testOneLevelDownAndEveryOfferedLevelUpAreOffered(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 3, 'wear' => 0, 'cost' => 200_000,   'action' => 3],
            ['level' => 4, 'wear' => 0, 'cost' => 400_000,   'action' => 4],
            ['level' => 5, 'wear' => 0, 'cost' => 700_000,   'action' => 5],
            ['level' => 6, 'wear' => 0, 'cost' => 900_000,   'action' => 6],
            ['level' => 7, 'wear' => 0, 'cost' => 1_500_000, 'action' => 7],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(level: 5),
            $carData,
            $this->wearParts(level: 5),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $levels = $this->levels($out['Engine']['options']);
        sort($levels);
        $this->assertSame([4, 5, 6, 7], $levels);
    }

    public function testEveryOptionNamesItsKind(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $this->carData([
                ['level' => 5, 'wear' => 20, 'cost' => 0,         'action' => -1],
                ['level' => 6, 'wear' => 0,  'cost' => 900_000,   'action' => 6],
                ['level' => 8, 'wear' => 0,  'cost' => 2_000_000, 'action' => 8],
            ]),
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );
        $byLevel = array_column($out['Engine']['options'], null, 'level');
        $this->assertSame('free_downgrade', $byLevel[5]['kind']);
        $this->assertSame('sidegrade', $byLevel[6]['kind']);
        $this->assertSame('upgrade', $byLevel[8]['kind']);

        $paid = $this->svc->advise(
            $this->flaggedEngine(),
            $this->carData([['level' => 5, 'wear' => 0, 'cost' => 700_000, 'action' => 5]]),
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );
        $this->assertSame('downgrade', $paid['Engine']['options'][0]['kind']);
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>, list<array<string, mixed>>}
     */
    private function seasonScenario(): array
    {
        return [
            ['power' => 10, 'handling' => 10, 'acceleration' => 10],
            ['power' => 90, 'handling' => 80, 'acceleration' => 85],
            $this->carData([
                ['level' => 5, 'wear' => 0, 'cost' => 700_000,   'action' => 5],
                ['level' => 6, 'wear' => 0, 'cost' => 900_000,   'action' => 6],
                ['level' => 7, 'wear' => 0, 'cost' => 1_500_000, 'action' => 7],
            ]),
        ];
    }

    /**
     * @param array<string, array{level: int, kind: string, cost: int}>|null $picks
     * @param array<string, mixed>|null $carData
     * @return array<string, mixed>
     */
    private function engineAdvice(?array $picks, ?array $carData = null): array
    {
        [$track, $car, $offered] = $this->seasonScenario();

        return $this->svc->advise(
            $this->flaggedEngine(),
            $carData ?? $offered,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
            [],
            $picks,
            'Most places the season can pay for',
        )['Engine'];
    }

    public function testThePlansPickIsTheRecommendation(): void
    {
        [$track, $car] = $this->seasonScenario();
        $engine = $this->engineAdvice(['Engine' => ['level' => 7, 'kind' => 'upgrade', 'cost' => 1_500_000]]);

        $options = $engine['options'];
        $this->assertSame(7, $options[0]['level']);
        $this->assertSame([7], array_column(array_filter($options, static fn(array $o): bool => $o['recommended']), 'level'));
        $this->assertSame('season', $options[0]['recommend_reason']);
        $this->assertTrue($engine['season']);
        $this->assertSame('Most places the season can pay for', $engine['season_reason']);

        $plain = $this->levels($this->engineAdvice(null)['options']);
        $this->assertSame(array_values(array_diff($plain, [7])), $this->levels(array_slice($options, 1)));
        $this->assertSame(1_500_000, $this->svc->summarise(['Engine' => $engine], $track, $car)['cost']);
    }

    public function testWithoutAPlanTheTrackFitRankingStands(): void
    {
        $engine = $this->engineAdvice(null);

        $this->assertFalse($engine['season']);
        $this->assertNull($engine['season_reason']);
        $this->assertNotSame('season', $engine['options'][0]['recommend_reason']);
    }

    public function testAPartThePlanKeepsIsRankedForThisRace(): void
    {
        foreach ([[], ['Gearbox' => ['level' => 7, 'kind' => 'upgrade', 'cost' => 1]]] as $picks) {
            $engine = $this->engineAdvice($picks);

            $this->assertFalse($engine['season']);
            $this->assertSame('No season pick for this part: ranked for this race', $engine['season_reason']);
            $this->assertSame($this->engineAdvice(null)['options'], $engine['options']);
        }
    }

    public function testAPickGproDoesNotOfferLeavesTheRanking(): void
    {
        $engine = $this->engineAdvice(['Engine' => ['level' => 2, 'kind' => 'downgrade', 'cost' => 1]]);

        $this->assertFalse($engine['season']);
        $this->assertSame($this->engineAdvice(null)['options'], $engine['options']);
    }

    /** The list stops one level down, the plan does not; and a spare is not the new part the plan paid for. */
    public function testThePlansOwnPartIsListedHoweverFarDownItLies(): void
    {
        $offered = $this->carData([
            ['level' => 3, 'wear' => 40, 'cost' => 0,       'action' => -3],
            ['level' => 3, 'wear' => 0,  'cost' => 200_000, 'action' => 3],
            ['level' => 6, 'wear' => 0,  'cost' => 900_000, 'action' => 6],
        ]);
        $this->assertNotContains(3, $this->levels($this->engineAdvice(null, $offered)['options']));

        $spare = $this->engineAdvice(['Engine' => ['level' => 3, 'kind' => 'free_downgrade', 'cost' => 0]], $offered);
        $new = $this->engineAdvice(['Engine' => ['level' => 3, 'kind' => 'downgrade', 'cost' => 200_000]], $offered);

        $this->assertSame([3, true, 0], [
            $spare['options'][0]['level'], $spare['options'][0]['is_free'], $spare['options'][0]['cost'],
        ]);
        $this->assertSame([3, false, 200_000], [
            $new['options'][0]['level'], $new['options'][0]['is_free'], $new['options'][0]['cost'],
        ]);
    }

    public function testWithoutASeasonOnlyLevelsWithinOneStepAreRecommended(): void
    {
        // Power-hungry track: every Engine level adds power, so L8 fits best, yet without a season plan
        // the recommendation stays within one level of the current L5.
        $track = ['power' => 20, 'handling' => 5, 'acceleration' => 5];
        $car   = ['power' => 80, 'handling' => 90, 'acceleration' => 85];
        $carData = $this->carData([
            ['level' => 4, 'wear' => 0, 'cost' => 300_000,   'action' => 4],
            ['level' => 5, 'wear' => 0, 'cost' => 500_000,   'action' => 5],
            ['level' => 6, 'wear' => 0, 'cost' => 700_000,   'action' => 6],
            ['level' => 7, 'wear' => 0, 'cost' => 900_000,   'action' => 7],
            ['level' => 8, 'wear' => 0, 'cost' => 1_100_000, 'action' => 8],
        ]);

        $options = $this->svc->advise(
            $this->flaggedEngine(level: 5),
            $carData,
            $this->wearParts(level: 5),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        )['Engine']['options'];

        $byLevel = array_column($options, null, 'level');
        $this->assertGreaterThan($byLevel[6]['fit'], $byLevel[8]['fit']);
        $recommended = array_column(array_filter($options, static fn(array $o): bool => $o['recommended']), 'level');
        $this->assertCount(1, $recommended);
        $this->assertSame([6], array_values($recommended));
        $this->assertTrue($options[0]['recommended']);
        $this->assertSame([4, 5, 6, 7, 8], (static function (array $l): array {
            sort($l);
            return $l;
        })($this->levels($options)));
    }

    public function testWithoutASeasonAndNothingWithinOneStepTheSmallestJumpIsRecommended(): void
    {
        $track = ['power' => 20, 'handling' => 5, 'acceleration' => 5];
        $car   = ['power' => 80, 'handling' => 90, 'acceleration' => 85];
        $carData = $this->carData([
            ['level' => 7, 'wear' => 0, 'cost' => 900_000,   'action' => 7],
            ['level' => 8, 'wear' => 0, 'cost' => 1_100_000, 'action' => 8],
        ]);

        $options = $this->svc->advise(
            $this->flaggedEngine(level: 5),
            $carData,
            $this->wearParts(level: 5),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        )['Engine']['options'];

        $recommended = array_values(array_column(array_filter($options, static fn(array $o): bool => $o['recommended']), 'level'));
        $this->assertSame([7], $recommended);
        $this->assertSame(7, $options[0]['level']);
        $this->assertSame('value', $options[0]['recommend_reason']);
    }

    public function testEachLevelYieldsExactlyOneOptionAndAFreeSpareBeatsAPaidPart(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        // Two ways to reach L5: a free garage spare and a paid fresh part.
        // Both survive, so the money buys nothing and only the free one shows.
        $carData = $this->carData([
            ['level' => 5, 'wear' => 20, 'cost' => 0,       'action' => -1],
            ['level' => 5, 'wear' => 0,  'cost' => 700_000, 'action' => 5],
            ['level' => 6, 'wear' => 0,  'cost' => 900_000, 'action' => 6],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $options = $out['Engine']['options'];
        $atFive = array_filter($options, static fn(array $o): bool => $o['level'] === 5);
        $this->assertCount(1, $atFive);

        $l5 = $this->atLevel($options, 5);
        $this->assertTrue($l5['is_free']);
        $this->assertSame(0, $l5['cost']);
    }

    public function testAlignmentOutranksCostWhenChoosingTheRecommendation(): void
    {
        // Handling-hungry track. Engine adds power (+6) and acceleration (+2),
        // so dropping a level moves the car's balance towards the track — even
        // though it is by far the most expensive option here.
        $track = ['power' => 5, 'handling' => 15, 'acceleration' => 5];
        $car   = ['power' => 100, 'handling' => 90, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 5, 'wear' => 0, 'cost' => 1_500_000, 'action' => 5],
            ['level' => 6, 'wear' => 0, 'cost' => 900_000,   'action' => 6],
            ['level' => 7, 'wear' => 0, 'cost' => 100_000,   'action' => 7],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $options = $out['Engine']['options'];
        $this->assertSame([5, 6, 7], $this->levels($options));
        $this->assertTrue($options[0]['recommended']);
        $this->assertSame(1_500_000, $options[0]['cost']);
        $this->assertGreaterThan(0.0, $options[0]['fit_delta']);
        $this->assertLessThan(0.0, $options[2]['fit_delta']);
    }

    public function testEveryOptionCarriesAPlainBalanceVerdictMatchingItsFitChange(): void
    {
        // Same handling-hungry track: one level down helps the balance, a fresh
        // part at the same level changes nothing, one level up hurts it. The UI
        // shows these words instead of a raw fit delta nobody can read.
        $track = ['power' => 5, 'handling' => 15, 'acceleration' => 5];
        $car   = ['power' => 100, 'handling' => 90, 'acceleration' => 85];
        $carData = $this->carData([
            ['level' => 5, 'wear' => 0, 'cost' => 1_500_000, 'action' => 5],
            ['level' => 6, 'wear' => 0, 'cost' => 900_000,   'action' => 6],
            ['level' => 7, 'wear' => 0, 'cost' => 100_000,   'action' => 7],
        ]);

        $out = $this->svc->advise($this->flaggedEngine(), $carData, $this->wearParts(), [], $track, $car, 0, [], 10_000_000);

        $byLevel = array_column($out['Engine']['options'], null, 'level');
        $this->assertSame('closer', $byLevel[5]['balance']);
        $this->assertSame('same', $byLevel[6]['balance']);
        $this->assertSame('further', $byLevel[7]['balance']);

        // The words follow the advisor's significance band, not the sign alone.
        foreach ($out['Engine']['options'] as $option) {
            $expected = match (true) {
                $option['fit_delta'] >= 0.25  => 'closer',
                $option['fit_delta'] <= -0.25 => 'further',
                default                       => 'same',
            };
            $this->assertSame($expected, $option['balance']);
        }
    }

    public function testTheRankedLeaderIsTheRecommendation(): void
    {
        $track = ['power' => 5, 'handling' => 15, 'acceleration' => 5];
        $car   = ['power' => 100, 'handling' => 90, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 5, 'wear' => 0, 'cost' => 1_500_000, 'action' => 5],
            ['level' => 6, 'wear' => 0, 'cost' => 900_000,   'action' => 6],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(end: 104.0),
            $carData,
            $this->wearParts(end: 104.0),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $options = $out['Engine']['options'];
        $this->assertTrue($options[0]['recommended']);
        $this->assertSame('fit', $options[0]['recommend_reason']);
        $this->assertSame([false], array_column(array_slice($options, 1), 'recommended'));
    }

    public function testTheLeaderIsFlaggedAsAValueWinWhenItOnlyBeatsTheRestOnPrice(): void
    {
        // A Gearbox level is worth 3 P / 1 H / 5 A, which against this track
        // pulls the car's balance in two directions at once: L5, L6 and L7 all
        // land in the same alignment band, so the free spare wins on price
        // alone. Calling that "best fit" would claim a win it did not earn.
        $track = ['power' => 17, 'handling' => 12, 'acceleration' => 9];
        $car   = ['power' => 82, 'handling' => 84, 'acceleration' => 83];

        $options = [];
        foreach ([
            ['level' => 5, 'wear' => 20, 'cost' => 0,       'action' => -1],
            ['level' => 6, 'wear' => 0,  'cost' => 900_000, 'action' => 6],
        ] as $o) {
            $options[] = [
                'value'    => ['value' => $o['action'], 'cost' => $o['cost']],
                'newLvl'   => (string) $o['level'],
                'newWear'  => (string) $o['wear'],
                'disabled' => 'false',
                'text'     => '',
            ];
        }

        $out = $this->svc->advise(
            [['part' => 'Gearbox', 'level' => 6, 'start' => 95, 'est' => 5.0, 'end' => 100.0]],
            ['gearOptions' => $options],
            ['Gearbox' => [
                'level' => 6, 'start' => 95, 'est' => 5.0, 'end' => 100.0, 'track_base' => 5.0,
            ]],
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $best = $out['Gearbox']['options'][0];
        $this->assertSame(5, $best['level']);
        $this->assertTrue($best['is_free']);
        $this->assertSame('value', $best['recommend_reason']);
    }

    public function testEveryOptionCarriesTheCarPhaItWouldProduce(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 7, 'wear' => 0, 'cost' => 1_500_000, 'action' => 7],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $this->assertSame(
            ['power' => 90.0, 'handling' => 80.0, 'acceleration' => 85.0],
            $out['Engine']['current']['pha'],
        );

        $up = $this->atLevel($out['Engine']['options'], 7);
        // Engine contributes P+6 / A+2 per level.
        $this->assertSame(['power' => 96.0, 'handling' => 80.0, 'acceleration' => 87.0], $up['pha']);
        $this->assertSame(['power' => 6.0, 'handling' => 0.0, 'acceleration' => 2.0], $up['pha_delta']);
    }

    public function testPlannedTrainingLapsRaiseEveryOptionsProjectedEndWear(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 5, 'wear' => 0, 'cost' => 700_000, 'action' => 5],
        ]);

        $noTraining = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );
        $withTraining = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
            ['Engine' => 12.5],
        );

        $before = $this->atLevel($noTraining['Engine']['options'], 5)['end'];
        $after  = $this->atLevel($withTraining['Engine']['options'], 5)['end'];

        // A fitted replacement runs the planned session too, so the training
        // wear lands on it at the same flat rate (testing wear is independent
        // of part level) as on the part it replaces.
        $this->assertEqualsWithDelta($before + 12.5, $after, 0.001);
    }

    public function testAnOptionThatCannotSurviveTrainingPlusRaceIsDropped(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        // Starts pre-worn: comfortably survivable on its own, doomed once a
        // long testing session is charged on top.
        $carData = $this->carData([
            ['level' => 5, 'wear' => 85, 'cost' => 700_000, 'action' => 5],
        ]);
        $args = fn(array $training): array => [
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
            $training,
        ];

        $noTraining = $this->svc->advise(...$args([]));
        $withTraining = $this->svc->advise(...$args(['Engine' => 40.0]));

        $this->assertNotSame([], $noTraining['Engine']['options']);
        $this->assertSame([], $withTraining['Engine']['options']);
    }

    public function testAnOptionEndingAboveNinetyNineIsDroppedAndOneEndingAtNinetyNineIsKept(): void
    {
        $carWear = new CarWearService(new PDO('sqlite::memory:'), [
            'driver_wear_factors' => ['concentration' => 1.0, 'talent' => 1.0, 'experience' => 1.0],
            'part_level_factors'  => [5 => 1.012],
        ]);
        $race = $carWear->projectEndWear(5.0, 5, 85.0, 1.0, 0) - 85.0;
        $advise = fn (float $end): array => $this->svc->advise(
            $this->flaggedEngine(),
            $this->carData([['level' => 5, 'wear' => 85, 'cost' => 700_000, 'action' => 5]]),
            $this->wearParts(),
            [],
            ['power' => 10, 'handling' => 10, 'acceleration' => 10],
            ['power' => 90, 'handling' => 80, 'acceleration' => 85],
            0,
            [],
            10_000_000,
            ['Engine' => $end - 85.0 - $race],
        );

        $this->assertSame([5], $this->levels($advise(99.0)['Engine']['options']));
        $this->assertSame([], $advise(99.5)['Engine']['options']);
    }

    public function testTrainingWearDefaultsToNothingForPartsWithNoPlannedSession(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 5, 'wear' => 0, 'cost' => 700_000, 'action' => 5],
        ]);

        $omitted = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );
        // A map that simply doesn't mention Engine must behave identically.
        $unrelated = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
            ['Gearbox' => 30.0],
        );

        $this->assertSame(
            $this->atLevel($omitted['Engine']['options'], 5)['end'],
            $this->atLevel($unrelated['Engine']['options'], 5)['end'],
        );
    }

    public function testAFreeSpareThatCannotSurviveFallsBackToThePaidPartAtThatLevel(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        // Free L5 spare starts at 95 % pre-worn, won't survive a big track.
        $carData = $this->carData([
            ['level' => 5, 'wear' => 95, 'cost' => 0,       'action' => -1],
            ['level' => 5, 'wear' => 0,  'cost' => 700_000, 'action' => 5],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(trackBase: 20.0),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $l5 = $this->atLevel($out['Engine']['options'], 5);
        $this->assertFalse($l5['is_free']);
        $this->assertSame(700_000, $l5['cost']);
    }

    public function testLevelsOutsideTheGroupOperatingBandAreDropped(): void
    {
        $track = ['power' => 10, 'handling' => 10, 'acceleration' => 10];
        $car   = ['power' => 90, 'handling' => 80, 'acceleration' => 85];

        // Group is 5..6, so the band is [4, 7]... but the flagged part sits at
        // L8, putting only L7 inside both the band and the ±1 window.
        $carData = $this->carData([
            ['level' => 7, 'wear' => 0, 'cost' => 1_500_000, 'action' => 7],
            ['level' => 8, 'wear' => 0, 'cost' => 1_800_000, 'action' => 8],
            ['level' => 9, 'wear' => 0, 'cost' => 2_500_000, 'action' => 9],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(level: 8),
            $carData,
            $this->wearParts(level: 8),
            [],
            $track,
            $car,
            0,
            [5, 5, 6, 6],
            10_000_000,
        );

        $this->assertSame([7], $this->levels($out['Engine']['options']));
    }

    public function testCashFilterDropsUnaffordablePaidOptionsButKeepsFreeSpares(): void
    {
        $track = ['power' => 11, 'handling' => 9, 'acceleration' => 10];
        $car   = ['power' => 11, 'handling' => 9, 'acceleration' => 10];

        $carData = $this->carData([
            ['level' => 5, 'wear' => 30, 'cost' => 0,         'action' => -1],
            ['level' => 6, 'wear' => 0,  'cost' => 9_000_000, 'action' => 6],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            500_000,
        );

        $this->assertSame([5], $this->levels($out['Engine']['options']));
        $this->assertTrue($out['Engine']['options'][0]['is_free']);
    }

    public function testWearFilterDropsOptionsThatWontSurvive(): void
    {
        $track = ['power' => 11, 'handling' => 9, 'acceleration' => 10];
        $car   = ['power' => 11, 'handling' => 9, 'acceleration' => 10];

        // The L1 fresh part starts at 70 %; the level-1 wear factor compounds
        // at risk 100 and pushes it past 100 %. L2 stays comfortably under.
        $carData = $this->carData([
            ['level' => 1, 'wear' => 70, 'cost' => 100_000, 'action' => 1],
            ['level' => 2, 'wear' => 0,  'cost' => 200_000, 'action' => 2],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(level: 2),
            $carData,
            $this->wearParts(trackBase: 8.0, level: 2),
            [],
            $track,
            $car,
            100,
            [],
            10_000_000,
        );

        $this->assertSame([2], $this->levels($out['Engine']['options']));
    }

    public function testEmptyOptionsWhenEverythingFiltersOut(): void
    {
        $track = ['power' => 11, 'handling' => 9, 'acceleration' => 10];
        $car   = ['power' => 11, 'handling' => 9, 'acceleration' => 10];

        $carData = $this->carData([
            ['level' => 6, 'wear' => 0, 'cost' => 9_000_000, 'action' => 6],
        ]);

        $out = $this->svc->advise(
            $this->flaggedEngine(),
            $carData,
            $this->wearParts(),
            [],
            $track,
            $car,
            0,
            [],
            100_000,
        );

        $this->assertSame([], $out['Engine']['options']);
    }

    public function testSummariseTotalsTheCostAndPhaShiftOfTheRecommendedPlan(): void
    {
        // Power-hungry track, so the recommendation on a must-replace part is
        // the level up — a real cost and a real PHA shift to total up.
        $track = ['power' => 15, 'handling' => 5, 'acceleration' => 5];
        $car   = ['power' => 100, 'handling' => 90, 'acceleration' => 85];

        $carData = $this->carData([
            ['level' => 6, 'wear' => 0, 'cost' => 900_000,   'action' => 6],
            ['level' => 7, 'wear' => 0, 'cost' => 1_500_000, 'action' => 7],
        ]);

        $advice = $this->svc->advise(
            $this->flaggedEngine(end: 104.0),
            $carData,
            $this->wearParts(end: 104.0),
            [],
            $track,
            $car,
            0,
            [],
            10_000_000,
        );

        $summary = $this->svc->summarise($advice, $track, $car);

        $this->assertSame(1_500_000, $summary['cost']);
        $this->assertSame(['power' => 100.0, 'handling' => 90.0, 'acceleration' => 85.0], $summary['before']['pha']);
        $this->assertSame(['power' => 106.0, 'handling' => 90.0, 'acceleration' => 87.0], $summary['after']['pha']);
        $this->assertGreaterThan($summary['before']['fit'], $summary['after']['fit']);
        $this->assertSame(
            ['power' => 15.0, 'handling' => 5.0, 'acceleration' => 5.0],
            $summary['track'],
        );
    }

    public function testPartsAreListedMostWornFirstWhateverOrderTheCallerPasses(): void
    {
        $raw = static fn (int $level, int $cost): array => [
            'value' => ['value' => $level, 'cost' => $cost], 'newLvl' => (string) $level, 'newWear' => '0',
            'disabled' => 'false', 'text' => '',
        ];
        $options = [$raw(6, 900_000), $raw(7, 1_500_000)];
        $wearParts = [];
        foreach (['Brakes', 'Engine', 'Gearbox'] as $label) {
            $wearParts[$label] = ['level' => 6, 'start' => 60, 'est' => 5.0, 'end' => 65.0, 'track_base' => 5.0];
        }
        $order = fn (array $flagged): array => array_keys($this->svc->advise(
            $flagged,
            ['engineOptions' => $options, 'gearOptions' => $options, 'brakesOptions' => $options],
            $wearParts,
            [],
            ['power' => 10, 'handling' => 10, 'acceleration' => 10],
            ['power' => 90, 'handling' => 80, 'acceleration' => 85],
            0,
            [],
            10_000_000,
        ));
        $brakes = ['part' => 'Brakes', 'level' => 6, 'start' => 60, 'est' => 32.0, 'end' => 92.0];
        $engine = ['part' => 'Engine', 'level' => 6, 'start' => 95, 'est' => 10.0, 'end' => 105.0];
        $gearbox = ['part' => 'Gearbox', 'level' => 6, 'start' => 95, 'est' => 10.0, 'end' => 105.0];

        $this->assertSame(['Engine', 'Gearbox', 'Brakes'], $order([$brakes, $gearbox, $engine]));
        $this->assertSame(['Engine', 'Gearbox', 'Brakes'], $order([$engine, $brakes, $gearbox]));
    }
}
