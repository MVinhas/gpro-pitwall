<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Cache\Adapter\NullCache;
use App\Database\DatabaseSeeder;
use App\Engineer\BoostPlanner;
use App\Engineer\CtrCeiling;
use App\Engineer\Money;
use App\Engineer\RaceEngineer;
use App\Engineer\SeasonObjective;
use App\Engineer\WeekendProblem;
use App\Repository\EconomyLedgerRepository;
use App\Repository\RaceHistoryRepository;
use App\Repository\RaceTelemetryRepository;
use App\Repository\SeasonBudgetRepository;
use App\Repository\SeasonObjectiveRepository;
use App\Repository\StandingsRepository;
use App\Repository\TrackRepository;
use App\Repository\WeekendChoiceRepository;
use App\Repository\WeekendStateRepository;
use App\Security\ApiTokenCrypto;
use App\Service\BoostFuelService;
use App\Service\CarWearPlannerService;
use App\Service\CarWearService;
use App\Service\CtrModelService;
use App\Service\FuelModel;
use App\Service\IdealPilotService;
use App\Service\PartSwapAdvisorService;
use App\Service\PartUpgradeAdvisorService;
use App\Service\PhaMatchService;
use App\Service\RaceEngineerService;
use App\Service\RecruitmentService;
use App\Service\RiskAdvisorService;
use App\Service\WearAdvisorService;
use App\Service\WeekendPlanner;
use App\Tests\Support\RecordingWeekendPlanner;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RaceEngineerService::class)]
final class RaceEngineerServiceTest extends TestCase
{
    private const int SEASON = 112;
    private const int USER = 1;
    private const float CTR_GAIN_FRACTION = 0.001;
    private const array CONTRIBUTION = [
        'Engine' => ['power' => 3, 'handling' => 1, 'acceleration' => 1],
        'Brakes' => ['power' => 0, 'handling' => 1, 'acceleration' => 2],
    ];
    /** With no energy corpus the cap is the division's estimate, which sits below these fixtures' wear ceiling. */
    private const string AMATEUR_ENERGY_REASON = "Capped at 35: a rough Amateur estimate of what your driver's energy allows";

    private PDO $db;
    private SeasonObjectiveRepository $pins;
    private StandingsRepository $standings;
    private WeekendStateRepository $weekends;
    private EconomyLedgerRepository $ledger;
    private SeasonBudgetRepository $budgets;
    private WeekendChoiceRepository $choices;
    private RaceEngineerService $service;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        (new DatabaseSeeder(
            $this->db,
            ['Concentration' => 'concentration'],
            ['Rookie', 'Amateur', 'Pro', 'Master', 'Elite'],
            [],
            new ApiTokenCrypto('engineer-test-secret'),
        ))->migrate();

        $this->pins = new SeasonObjectiveRepository($this->db);
        $this->standings = new StandingsRepository($this->db);
        $this->weekends = new WeekendStateRepository($this->db);
        $this->ledger = new EconomyLedgerRepository($this->db);
        $this->budgets = new SeasonBudgetRepository($this->db);
        $this->choices = new WeekendChoiceRepository($this->db);

        $this->service = $this->engineer();

        $this->db->exec(
            "INSERT INTO tracks (name, laps, distance, fuel_per_lap, fuel_per_lap_wet, boost_dry, boost_wet,
                overtaking, grip, tyre_wear, pit_time, wear_engine, wear_brakes, wear_electronics)
             VALUES ('Testring', 50, 250.0, 2.0, 3.0, 0.3, 0.4, 'Normal', 'Normal', 'Normal', 20.0, 40, 30, 10)"
        );
        // The testing track: seeded from the private track file where there is one, so both cases end on these values.
        $this->db->exec("INSERT OR IGNORE INTO tracks (name, laps, distance) VALUES ('Silverstone', 60, 308.0)");
        $this->db->exec(
            "UPDATE tracks SET laps = 60, distance = 308.0, wear_engine = 40, wear_brakes = 30, wear_electronics = 10
              WHERE name = 'Silverstone'"
        );
    }

    private function wearService(): CarWearService
    {
        return new CarWearService($this->db, [
            'driver_wear_factors' => ['concentration' => 1.0, 'talent' => 1.0, 'experience' => 1.0],
            'part_level_factors' => [1 => 1.05] + array_fill_keys(range(2, 11), 1.0),
        ]);
    }

    private function engineer(
        ?SeasonBudgetRepository $budgets = null,
        ?WeekendPlanner $planner = null,
        ?RaceTelemetryRepository $telemetry = null,
        bool $withChoices = true,
        ?RecruitmentService $recruitment = null,
    ): RaceEngineerService {
        $wear = $this->wearService();
        return new RaceEngineerService(
            $this->pins,
            $this->standings,
            $this->weekends,
            $this->ledger,
            new TrackRepository($this->db),
            $wear,
            new CarWearPlannerService($wear),
            $planner ?? new WeekendPlanner($wear, new NullCache(), self::CONTRIBUTION),
            new RaceHistoryRepository($this->db),
            $budgets ?? $this->budgets,
            new CtrCeiling($wear),
            new RiskAdvisorService(),
            new BoostFuelService(),
            new BoostPlanner($wear),
            new FuelModel(['fuel_factors' => [
                'conc' => 0.0, 'agg' => 0.0, 'exp' => 0.0, 'te' => 0.0,
                'eng_lvl' => 0.0, 'ele_lvl' => 0.0, 'constant' => 0.0,
            ]]),
            $telemetry ?? new RaceTelemetryRepository($this->db),
            $this->idealPilot(193),
            new CtrModelService(new RaceTelemetryRepository($this->db), new RaceHistoryRepository($this->db), new NullCache()),
            self::CTR_GAIN_FRACTION,
            $withChoices ? $this->choices : null,
            recruitment: $recruitment,
        );
    }

    private function idealPilot(int $talent): IdealPilotService
    {
        return new class ($talent) extends IdealPilotService {
            public function __construct(private readonly int $talent)
            {
            }

            public function getIdealPilot(string $division): array
            {
                return ['stats' => ['Talent' => $this->talent], 'count' => 1];
            }
        };
    }

    public function testBuildsObjectiveAndLinesFromStoredRows(): void
    {
        $this->seedPromotionFixture();

        $card = $this->service->forCockpit(self::USER, $this->cockpit());

        self::assertSame(self::SEASON, $card['season']);
        self::assertSame('promote', $card['objective']['objective']);
        self::assertFalse($card['objective']['pinned']);
        self::assertSame(['objective', 'cash'], array_slice(array_column($card['lines'], 'key'), 0, 2));
        $cash = $card['lines'][1];
        self::assertStringStartsWith('Season ends on about', $cash['answer']);
        // Without the season's first balance there is nothing to measure the end against.
        self::assertNull($cash['figure']);
    }

    public function testOfficeCashWinsOverTheMenus(): void
    {
        $this->seedPromotionFixture();
        $cashLine = fn (array $overrides): array
            => array_column($this->service->forCockpit(self::USER, $this->cockpit($overrides))['lines'], null, 'key')['cash'];

        $fromOffice = $cashLine([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'cash' => 9_000_000],
            'menu' => ['IDM' => 7, 'cash' => 5_000_000],
        ]);

        self::assertSame($cashLine(['menu' => ['IDM' => 7, 'cash' => 9_000_000]]), $fromOffice);
        self::assertNotSame($cashLine(['menu' => ['IDM' => 7, 'cash' => 5_000_000]]), $fromOffice);
    }

    public function testUsesTheLatestStandingsRowNotAfterTheNextRace(): void
    {
        $this->seedPromotionFixture();
        $this->standing(12, 20, 5);

        $card = $this->service->forCockpit(self::USER, $this->cockpit());

        self::assertSame(2, $card['objective']['numbers']['pos']);
        self::assertSame(9, $card['objective']['numbers']['races_left']);
    }

    public function testPinIsAppliedForTheCurrentSeasonOnly(): void
    {
        $this->seedPromotionFixture();

        self::assertTrue($this->service->pin(self::USER, self::SEASON - 1, 'stay'));
        self::assertFalse($this->service->forCockpit(self::USER, $this->cockpit())['objective']['pinned']);

        self::assertTrue($this->service->pin(self::USER, self::SEASON, 'stay'));
        $card = $this->service->forCockpit(self::USER, $this->cockpit());
        self::assertTrue($card['objective']['pinned']);
        self::assertSame('stay', $card['objective']['objective']);
        self::assertSame('promote', $card['objective']['proposed']);
    }

    public function testTheOldObjectivesPinAsStay(): void
    {
        self::assertTrue($this->service->pin(self::USER, self::SEASON, 'survive'));
        self::assertSame('stay', $this->pins->find(self::USER, self::SEASON));

        $this->pins->clear(self::USER, self::SEASON);
        self::assertTrue($this->service->pin(self::USER, self::SEASON, 'hold'));
        self::assertSame('stay', $this->pins->find(self::USER, self::SEASON));
    }

    public function testARookieIsAlwaysProposedPromote(): void
    {
        $this->standing(9, 27, 5);

        $rookie = $this->service->forCockpit(self::USER, $this->cockpit(['division' => 'Rookie']))['objective'];
        $amateur = $this->service->forCockpit(self::USER, $this->cockpit(['division' => 'Amateur']))['objective'];

        self::assertSame('promote', $rookie['objective']);
        self::assertSame('stay', $amateur['objective']);
    }

    public function testChooseRejectsUnknownItemOrChoice(): void
    {
        self::assertFalse($this->service->choose(self::USER, self::SEASON, 8, 'fuel', 'do'));
        self::assertFalse($this->service->choose(self::USER, self::SEASON, 8, 'testing', 'maybe'));
        self::assertSame([], $this->choices->choices(self::USER, self::SEASON, 8));
    }

    public function testChooseRejectsRaceOutOfRange(): void
    {
        self::assertFalse($this->service->choose(self::USER, self::SEASON, 0, 'testing', 'do'));
        self::assertFalse($this->service->choose(self::USER, self::SEASON, 18, 'testing', 'do'));
        self::assertFalse($this->service->choose(self::USER, 0, 8, 'testing', 'do'));
        self::assertSame([], $this->choices->choices(self::USER, self::SEASON, 0));
        self::assertSame([], $this->choices->choices(self::USER, self::SEASON, 18));
    }

    public function testChooseSavesAndClearDeletes(): void
    {
        self::assertTrue($this->service->choose(self::USER, self::SEASON, 8, 'testing', 'do'));
        self::assertTrue($this->service->choose(self::USER, self::SEASON, 8, 'training', 'skip'));
        self::assertSame(['testing' => 'do', 'training' => 'skip'], $this->service->choicesFor(self::USER, self::SEASON, 8));

        self::assertTrue($this->service->choose(self::USER, self::SEASON, 8, 'testing', 'clear'));
        self::assertSame(['training' => 'skip'], $this->service->choicesFor(self::USER, self::SEASON, 8));
    }

    public function testChoiceForAnotherRaceIsIgnored(): void
    {
        self::assertTrue($this->service->choose(self::USER, self::SEASON, 8, 'testing', 'do'));
        self::assertSame([], $this->service->choicesFor(self::USER, self::SEASON, 9));
    }

    public function testChoicesForIsEmptyWithoutARepository(): void
    {
        $this->choices->save(self::USER, self::SEASON, 8, 'testing', 'do');

        self::assertSame([], $this->engineer(withChoices: false)->choicesFor(self::USER, self::SEASON, 8));
    }

    public function testPinValues(): void
    {
        self::assertTrue($this->service->pin(self::USER, self::SEASON, 'stay'));
        self::assertSame('stay', $this->pins->find(self::USER, self::SEASON));

        self::assertFalse($this->service->pin(self::USER, self::SEASON, 'bogus'));
        self::assertSame('stay', $this->pins->find(self::USER, self::SEASON));

        self::assertTrue($this->service->pin(self::USER, self::SEASON, 'auto'));
        self::assertNull($this->pins->find(self::USER, self::SEASON));

        self::assertFalse($this->service->pin(self::USER, self::SEASON, 'bogus'));
        self::assertNull($this->pins->find(self::USER, self::SEASON));
    }

    public function testWearTrackAndWeatherDriveCtrRiskAndBoostLines(): void
    {
        $this->seedPromotionFixture();

        $keys = array_column($this->service->forCockpit(self::USER, $this->cockpit())['lines'], 'key');

        self::assertContains('ctr', $keys);
        self::assertContains('risk', $keys);
        self::assertContains('boost', $keys);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function boostLine(array $overrides = []): array
    {
        $lines = $this->service->forCockpit(self::USER, $this->cockpit($overrides))['lines'];

        return array_values(array_filter($lines, static fn (array $l): bool => $l['key'] === 'boost'))[0];
    }

    public function testBoostAdvisesEveryStintWhenTheWearAllowsIt(): void
    {
        $this->seedPromotionFixture();

        $boost = $this->boostLine();

        // 9 laps x 5 km x 0.3 = 13.5 L, rounded up. Level 5 parts wear the same at any CTR in this fixture.
        self::assertSame('Boost: 3 stints · +14 L', $boost['answer']);
        self::assertSame('No pace figure for this track; it buys no extra part this season', $boost['reason']);
    }

    public function testBoostLitresUseTheWetCoefficientWhenTheRaceStartsWet(): void
    {
        $this->seedPromotionFixture();
        $weather = ['q1_wet' => false, 'q2_wet' => false, 'race_rain_avg' => 60.0, 'race_start_wet' => true];

        // 9 laps x 5 km x 0.4 = 18 L
        self::assertSame('Boost: 3 stints · +18 L', $this->boostLine(['weather' => $weather])['answer']);
    }

    public function testBoostDropsTheStintsThatTakeAPartToTheLimit(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        // Level 1 wears 1.05^CTR here: 131 times the CTR 0 wear at CTR 100, so a boosted lap costs a lot.
        $engine = ['level' => 1, 'start' => 20, 'est' => 8.0, 'end' => 28.0, 'track_base' => 8.0];

        $boost = $this->boostLine([
            'office' => $this->office(['doneCarRepair' => '1']),
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma']],
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => ['Engine' => $engine]],
        ]);

        self::assertNotSame('Boost: 3 stints · +14 L', $boost['answer']);
        self::assertStringEndsWith('takes Engine to 100 %', $boost['reason']);
    }

    public function testBoostWithoutWearSaysItIsNotWeighed(): void
    {
        $this->seedPromotionFixture();

        $boost = $this->boostLine(['wear' => null]);

        self::assertSame('Boost: 3 stints · +14 L', $boost['answer']);
        self::assertSame('Fuel for 3 stints; the wear is unknown, so it is not weighed', $boost['reason']);
    }

    public function testBoostOnAHardTrackSaysSoNextToThePlaces(): void
    {
        $this->seedPromotionFixture();
        $this->db->exec("UPDATE tracks SET lap_length = 5.0, avg_speed = 180.0, overtaking = 'Very Hard'");

        $boost = $this->boostLine();

        self::assertSame('Boost: 3 stints · +14 L', $boost['answer']);
        self::assertMatchesRegularExpression(
            '/^Hard to pass here: about \d\.\d places, and it buys no extra part this season$/',
            $boost['reason'],
        );
    }

    public function testWithoutAnOutlookForcedSwapPartsCountAsFreshInTheCeilingAndArePricedFromTheSwapPlan(): void
    {
        $engine = ['level' => 1, 'start' => 95, 'est' => 40.0, 'end' => 135.0, 'track_base' => 8.0];
        $brakes = ['level' => 5, 'start' => 10, 'est' => 15.0, 'end' => 25.0, 'track_base' => 30.0];

        // Master's energy estimate (65) sits above the wear ceiling, so the ceiling is what the line shows.
        $lines = $this->service->forCockpit(99, $this->cockpit([
            'ctr' => 100,
            'division' => 'Master',
            'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => ['Engine' => $engine, 'Brakes' => $brakes]],
            'wear_advice' => [
                'swap' => [['part' => 'Engine', 'level' => 5, 'start' => 95, 'est' => 40.0, 'end' => 135.0]],
                'risky' => [], 'watch' => [], 'headline' => '',
            ],
            'swap_plan' => ['cost' => 200_000],
        ]))['lines'];
        $byKey = array_column($lines, null, 'key');

        self::assertSame('CTR 51', $byKey['ctr']['answer']);
        self::assertSame('Swap Engine', $byKey['parts']['answer']);
        self::assertSame('$200k', $byKey['parts']['figure']);
    }

    public function testAForcedSwapIsPaidAtGprosPriceForTheLevelItFits(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');

        $lines = $this->service->forCockpit(
            self::USER,
            $this->followCockpit(['Engine' => [1, 99], 'Brakes' => [1, 10]], 5_000_000),
        )['lines'];
        $byKey = array_column($lines, null, 'key');
        $engine = array_column($this->savedPlan()['rows'][0]['replaced'], null, 'part')['Engine'];
        $price = [1 => 100_000, 2 => 400_000][$engine['level']];

        self::assertSame($price, $engine['cost']);
        self::assertStringContainsString(
            'Engine ',
            ($byKey['parts']['answer'] ?? '') . ' ' . ($byKey['upgrades']['answer'] ?? ''),
        );
    }

    public function testCeilingIsStableWhenFollowed(): void
    {
        $this->seedPromotionFixture();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        $parts = [
            'Engine' => ['level' => 1, 'start' => 60, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
            'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 3.0],
        ];
        $swapAt100 = ['swap' => [['part' => 'Engine', 'level' => 5, 'start' => 60, 'est' => 50.0, 'end' => 110.0]]];
        $none = ['swap' => []];
        $targetAt = function (int $ctr, array $advice) use ($parts): string {
            $lines = $this->service->forCockpit(self::USER, $this->cockpit([
                'ctr' => $ctr,
                'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => $parts],
                'wear_advice' => $advice + ['risky' => [], 'watch' => [], 'headline' => ''],
            ]))['lines'];

            return array_column($lines, null, 'key')['ctr']['answer'];
        };

        $first = $targetAt(100, $swapAt100);
        self::assertMatchesRegularExpression('/^CTR \d+$/', $first);
        $target = (int) substr($first, 4);
        self::assertLessThan(100, $target);

        self::assertSame($first, $targetAt($target, $none));
    }

    public function testWithoutAnOutlookStayAdvisesTheBreakCeilingAndHoldsStill(): void
    {
        $parts = [
            'Engine' => ['level' => 1, 'start' => 85, 'est' => 0.0, 'end' => 0.0, 'track_base' => 6.0],
            'Gearbox' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 6.0],
        ];
        // At CTR 100 the advisor forces the Engine swap; at the advised CTR it ends in the red, which is safe.
        $forcedAt100 = ['swap' => [['part' => 'Engine', 'level' => 1, 'start' => 85, 'est' => 40.7, 'end' => 125.7]], 'risky' => [], 'watch' => [], 'headline' => ''];
        $riskyOnly = ['swap' => [], 'risky' => [['part' => 'Engine', 'level' => 1, 'start' => 85, 'est' => 14.0, 'end' => 99.0]], 'watch' => [], 'headline' => ''];
        $ctrLine = function (int $ctr, array $advice) use ($parts): array {
            $lines = $this->service->forCockpit(99, $this->cockpit([
                'ctr' => $ctr,
                'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => $parts],
                'wear_advice' => $advice,
            ]))['lines'];

            return array_column($lines, null, 'key')['ctr'];
        };

        $this->service->pin(99, self::SEASON, 'promote');
        $breakCeiling = (int) substr($ctrLine(100, $forcedAt100)['answer'], 4);
        $this->service->pin(99, self::SEASON, 'stay');
        $stay = $ctrLine(100, $forcedAt100);
        $target = (int) substr($stay['answer'], 4);
        $followed = $ctrLine($target, $riskyOnly);

        self::assertLessThan(100, $breakCeiling);
        self::assertSame($breakCeiling, $target);
        self::assertSame('the highest CTR where no part breaks; season costs unknown', $stay['reason']);
        self::assertSame($stay['answer'], $followed['answer']);
        self::assertSame($stay['reason'], $followed['reason']);
    }

    public function testWithoutWearTheCtrLineIsOmitted(): void
    {
        $this->seedPromotionFixture();

        $keys = array_column($this->service->forCockpit(self::USER, $this->cockpit(['wear' => null]))['lines'], 'key');

        self::assertNotContains('ctr', $keys);
        self::assertContains('risk', $keys);
        self::assertContains('boost', $keys);
    }

    public function testATrackMissingFromTheDatabaseKeepsCtrButOmitsRiskAndBoost(): void
    {
        $this->seedPromotionFixture();

        $keys = array_column(
            $this->service->forCockpit(self::USER, $this->cockpit(['track_name' => 'Nowhere']))['lines'],
            'key',
        );

        self::assertContains('ctr', $keys);
        self::assertNotContains('risk', $keys);
        self::assertNotContains('boost', $keys);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, array<string, mixed>>
     */
    private function linesOnAnUnknownTrack(array $overrides = []): array
    {
        $lines = $this->service->forCockpit(self::USER, $this->cockpit($overrides + [
            'track_name' => 'Newring (Nowhere)',
            'wear' => ['error' => 'Track not found: Newring'],
            'wear_advice' => null,
            'car' => ['usaChassis' => 97, 'usaFWing' => 94, 'usaGear' => 94, 'usaEngine' => 77],
            'season_calendar' => [['race' => 9, 'track_name' => 'Testring'], ['race' => 10, 'track_name' => 'Newring']],
        ]))['lines'];

        return array_column($lines, null, 'key');
    }

    public function testATrackWithNoRowAndNoWearSaysSoInsteadOfNothingToSwap(): void
    {
        $this->seedPromotionFixture();

        $lines = $this->linesOnAnUnknownTrack();

        self::assertSame('No wear figures for Newring', $lines['parts']['answer']);
        self::assertSame(
            'Check the swaps yourself; most worn: Chassis 97 %, Front Wing 94 %, Gearbox 94 %',
            $lines['parts']['reason'],
        );
        self::assertSame('No race settings for Newring', $lines['ctr']['answer']);
        self::assertArrayNotHasKey('risk', $lines);
        self::assertArrayNotHasKey('boost', $lines);
    }

    public function testWithoutTheTracksWearTheTestingGateReadsTheCarsWear(): void
    {
        $this->seedPromotionFixture();

        $testing = $this->linesOnAnUnknownTrack([
            'testing_open' => true,
            'testing_track' => 'Kyalami',
            'testing_targets' => [[
                'offset' => 3, 'season' => 'current', 'race' => 13, 'track_id' => 1, 'track_name' => 'Testring',
                'power' => 1, 'handling' => 1, 'acceleration' => 1,
            ]],
        ])['testing'];

        self::assertSame('Testing blocked', $testing['answer']);
        self::assertStringStartsWith('Chassis at 97 %, Front Wing at 94 %, Gearbox at 94 %', $testing['reason']);
    }

    public function testPushAdviceFollowsTheNextRacesRound(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $calendar = [
            ['race' => 9, 'track_name' => 'Alpha'],
            ['race' => 10, 'track_name' => 'Beta'],
            ['race' => 11, 'track_name' => 'Gamma'],
        ];
        // The rating only shows below the energy cap: a worn engine keeps the wear ceiling under it, and a manager
        // with no stored costs (no plan) keeps the line on the wear ceiling.
        $reasonFor = function (int $raceNb) use ($calendar): string {
            $lines = $this->service->forCockpit(99, $this->cockpit([
                'office' => ['seasonNb' => self::SEASON, 'raceNb' => $raceNb],
                'car' => $this->pricedCar(),
                'season_calendar' => $calendar,
                'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => [
                    'Engine' => ['level' => 1, 'start' => 80, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
                    'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 3.0],
                ]],
            ]))['lines'];

            return array_column($lines, null, 'key')['ctr']['reason'];
        };

        // Alpha wears the 10x engine, Beta the cheap brakes, Gamma everything alike.
        self::assertStringStartsWith('Race rated Hold back: ', $reasonFor(9));
        self::assertStringStartsWith('Race rated Push: the highest CTR where no part breaks', $reasonFor(10));
        self::assertStringStartsWith('Race rated Normal: ', $reasonFor(11));
    }

    public function testStaleSetupKeepsTheRiskLineWithoutWeather(): void
    {
        $this->seedPromotionFixture();

        $lines = $this->service->forCockpit(
            self::USER,
            $this->cockpit(['weather' => null, 'setup_stale' => true]),
        )['lines'];
        $risk = array_values(array_filter($lines, static fn (array $l): bool => $l['key'] === 'risk'))[0];

        self::assertSame('After you save the race setup', $risk['answer']);
    }

    public function testATestingSessionAlwaysCostsOneMillion(): void
    {
        $this->seedPromotionFixture();
        $testingAfter = function (): array {
            $lines = $this->service->forCockpit(self::USER, $this->cockpit([
                'testing_open' => true,
                'testing_track' => 'Silverstone',
                'testing_targets' => [[
                    'offset' => 3, 'season' => 'current', 'race' => 13, 'track_id' => 1, 'track_name' => 'Testring',
                    'power' => 1, 'handling' => 1, 'acceleration' => 1,
                ]],
            ]))['lines'];

            return array_column($lines, null, 'key')['testing'];
        };

        $firstOfTheSeason = $testingAfter();
        $this->movement('Testing session 1', -80_000, 8);
        $afterACheaperEntry = $testingAfter();

        self::assertSame('$1M', $firstOfTheSeason['figure']);
        self::assertStringNotContainsString('unknown', $firstOfTheSeason['answer'] . $firstOfTheSeason['reason']);
        self::assertSame($firstOfTheSeason, $afterACheaperEntry);
    }

    public function testNoStoredRowsStillReturnsLines(): void
    {
        $card = $this->service->forCockpit(99, $this->cockpit(['menu' => ['cash' => 1_000_000]]));

        self::assertNull($card['objective']['objective']);
        self::assertSame('Objective unknown', $card['objective']['label']);
        self::assertSame('objective', $card['lines'][0]['key']);
        self::assertSame('cash', $card['lines'][1]['key']);
        self::assertSame('Costs unknown — sync once after a race', $card['lines'][1]['answer']);
    }

    public function testSeasonOverReturnsOnlyTheObjectiveLine(): void
    {
        $this->seedPromotionFixture();
        $this->standing(17, 2, 120);

        $card = $this->service->forCockpit(self::USER, $this->cockpit(['office' => [
            'seasonNb' => self::SEASON, 'raceNb' => 18,
        ]]));

        self::assertTrue($card['objective']['over']);
        self::assertCount(1, $card['lines']);
    }

    public function testSeasonOverGivesNoTyrePanel(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();
        $this->standing(17, 2, 120);

        $card = $this->service->forCockpit(self::USER, $this->tyreCockpit([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 18, 'tyreSupplierId' => 0],
        ]));

        self::assertTrue($card['objective']['over']);
        self::assertNull($card['tyres']);
    }

    public function testAdviceIgnoresTheCurrentCtr(): void
    {
        $this->seedPromotionFixture();
        $this->service->pin(self::USER, self::SEASON, 'stay');

        // The Cockpit's own advice changes with the CTR: at 100 it forces the Engine swap, lower it doesn't.
        $lines = [];
        foreach ([0, 30, 60, 100] as $ctr) {
            $lines[$ctr] = $this->stayCtrLine($ctr, $ctr === 100 ? $this->swapAt100() : $this->noSwap());
        }

        self::assertLessThan(100, (int) substr($lines[0]['answer'], 4));
        foreach ($lines as $line) {
            self::assertSame($lines[0]['answer'], $line['answer']);
            self::assertSame($lines[0]['reason'], $line['reason']);
        }
    }

    public function testFollowingUseNGivesNAgain(): void
    {
        $this->seedPromotionFixture();
        $this->service->pin(self::USER, self::SEASON, 'stay');

        $first = $this->stayCtrLine(100, $this->swapAt100());
        $target = (int) substr($first['answer'], 4);
        self::assertLessThan(100, $target);
        self::assertSame('Use ' . $target, $first['action']['label'] ?? null);

        $followed = $this->stayCtrLine($target, $this->noSwap());

        self::assertSame($first['answer'], $followed['answer']);
        self::assertSame($first['reason'], $followed['reason']);
        self::assertNull($followed['action']);
    }

    public function testStaleDataGivesOneLineAndSavesNothing(): void
    {
        $this->seedPromotionFixture();
        $this->service->forCockpit(self::USER, $this->cockpit());
        $before = $this->budgets->latest(self::USER);
        self::assertNotNull($before);
        $this->pins->save(self::USER, self::SEASON, 'stay');

        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        self::assertIsString($log);
        $prior = ini_set('error_log', $log);
        try {
            $card = $this->service->forCockpit(
                self::USER,
                $this->cockpit(['office' => ['seasonNb' => self::SEASON, 'raceNb' => 11]]),
                stale: true,
            );
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $prior);
            unlink($log);
        }

        self::assertSame([[
            'key' => 'stale',
            'answer' => 'New race weekend',
            'figure' => null,
            'reason' => "Re-sync for this weekend's advice",
            'anchor' => null,
            'tone' => 'amber',
            'action' => null,
            'step' => 'season',
        ]], $card['lines']);
        self::assertSame(self::SEASON, $card['season']);
        self::assertSame($before, $this->budgets->latest(self::USER));
        self::assertSame('stay', $this->pins->find(self::USER, self::SEASON));
        self::assertStringNotContainsString('[Engineer]', $logged);
    }

    public function testFreshDataStillAdvises(): void
    {
        $this->seedPromotionFixture();

        $card = $this->service->forCockpit(self::USER, $this->cockpit(), stale: false);

        self::assertSame(
            ['objective', 'cash', 'parts', 'upgrades', 'testing', 'training', 'ctr', 'risk', 'boost'],
            array_column($card['lines'], 'key'),
        );
    }

    public function testPlanIsSavedForTheSeason(): void
    {
        $this->seedPromotionFixture();

        $this->service->forCockpit(self::USER, $this->cockpit());
        $saved = $this->budgets->find(self::USER, self::SEASON);

        self::assertNotNull($saved);
        self::assertSame(3, $saved['plan']['v']);
        self::assertSame(10, $saved['race']);
        self::assertSame(10, $saved['plan']['race']);
    }

    private function recorder(bool $fails = false): RecordingWeekendPlanner
    {
        return new RecordingWeekendPlanner($this->wearService(), self::CONTRIBUTION, $fails);
    }

    /**
     * The weekend the planner is asked about, for a cockpit.
     *
     * @param array<string, mixed> $cockpit
     */
    private function askedFor(array $cockpit): WeekendProblem
    {
        $planner = $this->recorder();
        $this->engineer(planner: $planner)->forCockpit(self::USER, $cockpit);
        self::assertNotSame([], $planner->asked);

        return $planner->asked[array_key_last($planner->asked)];
    }

    public function testThePlannerIsGivenTheWholeWeekend(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->paceTrack('Gamma', 5.0, 200.0);

        $asked = $this->askedFor($this->followCockpit(['Engine' => [2, 95], 'Brakes' => [1, 50]], 5_000_000));

        self::assertSame('promote', $asked->objective);
        self::assertSame('Amateur', $asked->division);
        self::assertSame([10, 11, 12], array_column($asked->races, 'race'));
        self::assertSame(['power' => 5, 'handling' => 3, 'acceleration' => 2], $asked->races[0]['demand']);
        self::assertSame(50, $asked->races[0]['laps']);
        self::assertEqualsWithDelta(8.0, $asked->races[0]['base']['Engine'] ?? 0, 0.01);
        self::assertGreaterThan(0.0, $asked->races[0]['pace']);
        self::assertEquals(['level' => 2, 'start' => 95], $asked->parts['Engine']);
        self::assertSame(400_000, $asked->prices['Engine'][2]);
        self::assertArrayHasKey(3, $asked->prices['Engine']);
        self::assertSame(5_000_000, $asked->cash);
        // Salaries $150k and tyres $20k; sponsors $300k and the finish $100k.
        self::assertSame(170_000, $asked->committed);
        self::assertSame(400_000, $asked->income);
        self::assertFalse($asked->locked);
        self::assertNull($asked->session);
        self::assertTrue($asked->levelsLast);
    }

    public function testChoicesReachThePlanner(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $cockpit = $this->testingCockpit($this->testedParts(10, 10), [
            'training_laps' => 0,
            'testing_laps_left' => 80,
            'training_courses' => [['name' => 'Yoga', 'score' => 1.0, 'cost' => 700_000, 'gains' => ['concentration' => 5.0]]],
            'staff_courses' => [['value' => 'efficiency', 'name' => 'Efficiency training', 'cost' => '1000000']],
        ]);
        $this->service->pin(self::USER, self::SEASON, 'stay');

        $open = $this->askedFor($cockpit);
        self::assertSame([null, null, 0], [$open->testing, $open->smoking, $open->spend]);
        self::assertSame(80, $open->session['laps'] ?? null);

        foreach (['testing' => 'do', 'training' => 'do', 'staff' => 'do', 'smoke' => 'skip'] as $item => $choice) {
            $this->service->choose(self::USER, self::SEASON, 10, $item, $choice);
        }
        $chosen = $this->askedFor($cockpit);
        self::assertSame(['do', 'skip', 1_700_000], [$chosen->testing, $chosen->smoking, $chosen->spend]);

        $asked = $this->askedFor(['training_laps' => 30] + $cockpit);
        self::assertSame(30, $asked->session['laps'] ?? null);
        self::assertSame(1_000_000, $asked->session['cost'] ?? null);

        $more = $this->askedFor(['training_laps' => 30, 'office' => $this->office(['doneTesting' => '20'])] + $cockpit);
        self::assertSame(0, $more->session['cost'] ?? null, 'the session is paid for once a race');
    }

    /** One plan for both screens: the same money, courses, session and choices, so the picks can't disagree. */
    public function testTheCockpitCardAsksForTheEngineersOwnWeekend(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $cockpit = $this->testingCockpit($this->testedParts(88, 10), [
            'training_laps' => 0,
            'testing_laps_left' => 100,
            'training_courses' => [['name' => 'Yoga', 'score' => 1.0, 'cost' => 700_000, 'gains' => ['concentration' => 5.0]]],
            'staff_courses' => [['value' => 'efficiency', 'name' => 'Efficiency training', 'cost' => '1000000']],
        ]);
        foreach ([[], ['staff' => 'do', 'training' => 'do'], ['testing' => 'do'], ['smoke' => 'do']] as $choices) {
            foreach ($choices as $item => $choice) {
                $this->service->choose(self::USER, self::SEASON, 10, $item, $choice);
            }
            $planner = $this->recorder();
            $this->engineer(planner: $planner)->swapPicks(self::USER, $cockpit);

            self::assertEquals($this->askedFor($cockpit), $planner->asked[array_key_last($planner->asked)]);
        }
    }

    public function testNoSessionIsPlannedWhereNoneCanRun(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $sessionWith = fn (array $extra): ?array => $this->askedFor(
            $this->testingCockpit($this->testedParts(10, 10), $extra + ['training_laps' => 0]),
        )->session;

        self::assertNotNull($sessionWith([]));
        self::assertNull($sessionWith(['testing_open' => false]));
        self::assertNull($sessionWith(['testing_targets' => []]));
        self::assertNull($sessionWith(['division' => 'Rookie']));
        self::assertNull($sessionWith(['office' => $this->office(['doneTesting' => '100'])]));
        self::assertNull($sessionWith(['testing_laps_left' => 0]));
    }

    public function testRiskAndBonusComeFromTheRacesRun(): void
    {
        $this->seedPromotionFixture();
        $history = $this->db->prepare(
            'INSERT INTO user_race_history (user_id, season, race, clear_dry_risk, final_pos) VALUES (1, 112, :r, :ctr, 9)'
        );
        self::assertSame(0, $this->askedFor($this->cockpit())->bonus);
        foreach (range(1, 9) as $race) {
            $history->execute([':r' => $race, ':ctr' => $race < 9 ? 10 : 28]);
        }

        $asked = $this->askedFor($this->cockpit());
        self::assertSame(12.0, $asked->usualCtr);
        self::assertSame(5_000_000, $asked->bonus);
    }

    public function testAPlannerFailureIsLoggedAndLeavesThePlanlessCard(): void
    {
        $this->seedPromotionFixture();
        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        self::assertIsString($log);
        $prior = ini_set('error_log', $log);

        try {
            $card = $this->engineer(planner: $this->recorder(fails: true))->forCockpit(self::USER, $this->cockpit());
        } finally {
            ini_set('error_log', $prior === false ? '' : $prior);
        }
        $logged = (string) file_get_contents($log);
        unlink($log);

        self::assertStringContainsString('[Engineer] RuntimeException', $logged);
        self::assertSame([], $card['options']);
        self::assertContains('ctr', array_column($card['lines'], 'key'));
        self::assertNull($this->budgets->find(self::USER, self::SEASON));
    }

    public function testTheCockpitsSwapCardAsksThePlanAtItsOwnSliders(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        $cockpit = $this->followCockpit(['Engine' => [2, 91], 'Brakes' => [1, 10]], 5_000_000);

        $picks = $this->service->swapPicks(self::USER, $cockpit);
        $tested = $this->service->swapPicks(self::USER, ['training_wear' => ['Engine' => 9.0]] + $cockpit);

        self::assertSame([], $picks['picks']['Engine'] ?? []);
        self::assertNotSame([], $tested['picks']['Engine'] ?? []);
        self::assertSame('Keeps the car as strong over the season for the least money', $picks['why'] ?? null);
        self::assertNull($this->budgets->find(self::USER, self::SEASON));
        self::assertNull($this->service->swapPicks(self::USER, ['season_calendar' => []] + $cockpit));
    }

    public function testBeforeTheFirstRaceTheOutlookUsesLastSeasonsFinalRace(): void
    {
        $this->seedPromotionFixture(self::SEASON - 1);

        $this->service->forCockpit(self::USER, $this->cockpit());

        self::assertNotNull($this->budgets->find(self::USER, self::SEASON));

        $this->service->forCockpit(99, $this->cockpit());

        self::assertNull($this->budgets->find(99, self::SEASON));
    }

    public function testSeasonStartComesFromTheLedger(): void
    {
        $this->seedPromotionFixture();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        $this->ledger->save([
            'user_id' => self::USER, 'season' => self::SEASON, 'race' => 1, 'source' => 'economy',
            'occurred_at' => '2026-10-01 12:00:00', 'description' => 'Sponsor Acme', 'amount' => 300_000,
            'balance_after' => 4_300_000, 'fingerprint' => sha1('season-start'),
        ]);

        $lines = $this->service->forCockpit(self::USER, $this->cockpit())['lines'];

        // The ledger's first balance less what moved it: $4M in hand before the season's first payment.
        self::assertStringEndsWith(' on your start', (string) array_column($lines, null, 'key')['cash']['figure']);
        self::assertSame(4_000_000, $this->savedPlan()['season_start']);
    }

    public function testSeasonStartReadsRaceOneTheWayTheProjectorStoresIt(): void
    {
        $this->seedPromotionFixture();
        $this->ledger->save([
            'user_id' => self::USER, 'season' => self::SEASON, 'race' => 1, 'source' => 'race',
            'occurred_at' => null, 'description' => 'Race prize', 'amount' => 1_200_000,
            'balance_after' => null, 'fingerprint' => sha1('race|1|prize'),
        ]);
        // EconomyHistory's race 1 lines, in API order: one shared second, newest first.
        $lines = [
            ['Tyre supplier costs (Pipirelli)', -250_000, 27_472_820],
            ['Facility costs', 0, 27_722_820],
            ['Salary for your staff', -298_000, 27_722_820],
            ['Salary for your driver', -888_060, 28_020_820],
            ['Sponsor money', 1_000_000, 28_908_880],
        ];
        foreach ($lines as [$description, $amount, $after]) {
            $this->ledger->save([
                'user_id' => self::USER, 'season' => self::SEASON, 'race' => 1, 'source' => 'economy',
                'occurred_at' => 'Jun 11th 2024, 23:06:43', 'description' => $description, 'amount' => $amount,
                'balance_after' => $after, 'fingerprint' => sha1('economy|' . $description . $after),
            ]);
        }

        $this->service->forCockpit(self::USER, $this->cockpit());

        self::assertSame(27_908_880, $this->budgets->find(self::USER, self::SEASON)['plan']['season_start'] ?? null);
    }

    public function testUnknownOutlookKeepsTheP12aCashLineAndSafetyCtr(): void
    {
        // A worn engine keeps the wear ceiling under the energy cap, so the line shows the safety CTR.
        $lines = $this->service->forCockpit(99, $this->cockpit([
            'menu' => ['cash' => 1_000_000],
            'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => [
                'Engine' => ['level' => 1, 'start' => 80, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
                'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 3.0],
            ]],
        ]))['lines'];
        $byKey = array_column($lines, null, 'key');

        self::assertSame('Costs unknown — sync once after a race', $byKey['cash']['answer']);
        self::assertSame('CTR 17', $byKey['ctr']['answer']);
        self::assertStringEndsWith('season costs unknown', $byKey['ctr']['reason']);
        self::assertNull($this->budgets->find(99, self::SEASON));
    }

    public function testUnknownNextRaceWearGivesNoPlan(): void
    {
        $this->seedPromotionFixture();

        $lines = $this->service->forCockpit(self::USER, $this->cockpit(['season_calendar' => [
            ['race' => 9, 'track_name' => 'Testring'],
            ['race' => 10, 'track_name' => 'Nowhere'],
            ['race' => 11, 'track_name' => 'Testring'],
        ]]))['lines'];

        self::assertSame(self::AMATEUR_ENERGY_REASON, array_column($lines, null, 'key')['ctr']['reason']);
        self::assertNull($this->budgets->find(self::USER, self::SEASON));
    }

    public function testNextRaceBaseMissingAPartGivesNoPlan(): void
    {
        $this->seedPromotionFixture();
        $parts = $this->cockpit()['wear']['parts'];
        $parts['Phantom'] = ['level' => 5, 'start' => 10, 'est' => 15.0, 'end' => 25.0, 'track_base' => 30.0];

        $lines = $this->service->forCockpit(self::USER, $this->cockpit([
            'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => $parts],
        ]))['lines'];

        self::assertSame(self::AMATEUR_ENERGY_REASON, array_column($lines, null, 'key')['ctr']['reason']);
        self::assertNull($this->budgets->find(self::USER, self::SEASON));
    }

    public function testWholeCardIsIdenticalAtAnyCurrentCtr(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->movement('Testing session 1', -150_000, 8);

        $cardAt = function (int $ctr): array {
            $cockpit = $this->upgradeCockpit($ctr);
            $cockpit['wear_advice'] = $this->adviceAt($ctr, $cockpit['wear']['parts']);

            return $this->service->forCockpit(self::USER, $cockpit)['lines'];
        };

        // The CTR line's figure is the one place the current CTR is meant to show ("On N now").
        $withoutCurrentCtr = static function (array $lines, int $ctr): array {
            foreach ($lines as &$line) {
                if ($line['key'] === 'ctr') {
                    self::assertSame('On ' . $ctr . ' now', $line['figure']);
                    $line['figure'] = null;
                    $line['action'] = null;
                }
            }

            return $lines;
        };
        $low = $withoutCurrentCtr($cardAt(0), 0);
        $high = $withoutCurrentCtr($cardAt(80), 80);

        self::assertContains('upgrades', array_column($low, 'key'));
        self::assertSame($low, $high);
    }

    public function testStaffNudgeFromGroupStaff(): void
    {
        $this->seedPromotionFixture();
        $this->service->pin(self::USER, self::SEASON, 'promote');

        $lines = $this->service->forCockpit(self::USER, $this->cockpit([
            'group_staff' => $this->groupStaff(40, 20),
        ]))['lines'];
        $staff = array_column($lines, null, 'key')['staff'] ?? null;

        self::assertNotNull($staff);
        self::assertSame('Staff and facilities trail your group', $staff['answer']);
        self::assertStringContainsString('20th of 40', $staff['reason']);
    }

    public function testNoNudgeWhenGroupStaffIsEmpty(): void
    {
        $this->seedPromotionFixture();
        $this->service->pin(self::USER, self::SEASON, 'promote');

        foreach ([[], ['managers' => []]] as $groupStaff) {
            $lines = $this->service->forCockpit(self::USER, $this->cockpit(['group_staff' => $groupStaff]))['lines'];
            self::assertNotContains('staff', array_column($lines, 'key'));
        }
        $lines = $this->service->forCockpit(self::USER, $this->cockpit())['lines'];
        self::assertNotContains('staff', array_column($lines, 'key'));
    }

    /** @return array{managers: list<array<string, int>>} staff OA falls with rank; the manager is at $ownRank */
    private function groupStaff(int $size, int $ownRank): array
    {
        $managers = [];
        for ($rank = 1; $rank <= $size; $rank++) {
            $managers[] = ['IDM' => $rank === $ownRank ? 7 : 100 + $rank, 'staffOA' => 1000 - $rank * 10];
        }

        return ['managers' => $managers];
    }

    /**
     * A cockpit with a priced car that offers Engine and Brakes one level up, a two-race calendar with
     * known PHA demand, and level 1 parts.
     *
     * @return array<string, mixed>
     */
    private function upgradeCockpit(int $ctr): array
    {
        $car = $this->pricedCar(200_000);
        foreach (['Engine' => 300_000, 'Brakes' => 150_000] as $label => $price) {
            $options = CarWearService::PARTS_MAP[$label]['options'];
            $car[$options][] = ['value' => ['value' => 1, 'cost' => $price], 'newLvl' => '2'];
        }
        $demand = ['power' => 5, 'handling' => 3, 'acceleration' => 2];

        return $this->cockpit([
            'ctr' => $ctr,
            'car' => $car,
            'season_calendar' => [
                ['race' => 10, 'track_name' => 'Gamma'] + $demand,
                ['race' => 11, 'track_name' => 'Gamma'] + $demand,
            ],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => [
                'Engine' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
                'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
            ]],
        ]);
    }

    /**
     * The Cockpit's wear advice at the given CTR, the way WearAdvisorService buckets it.
     *
     * @param array<string, array{level: int, start: int, track_base: float}> $parts
     * @return array{swap: list<array<string, mixed>>, risky: list<array<string, mixed>>, watch: list<mixed>, headline: string}
     */
    private function adviceAt(int $ctr, array $parts): array
    {
        $advice = ['swap' => [], 'risky' => [], 'watch' => [], 'headline' => ''];
        foreach ($parts as $label => $part) {
            $est = round($part['track_base'] * 1.05 ** $ctr, 1);
            $end = $part['start'] + $est;
            $row = ['part' => $label, 'level' => $part['level'], 'start' => $part['start'], 'est' => $est, 'end' => $end];
            if ($end >= 100) {
                $advice['swap'][] = $row;
            } elseif ($end >= 90) {
                $advice['risky'][] = $row;
            }
        }

        return $advice;
    }

    public function testAPartEndingInTheRedIsNeverOfferedASwapAtAnyCtr(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        // Both parts finish the race, one of them in the red whatever the Cockpit's CTR says.
        $parts = [
            'Engine' => ['level' => 1, 'start' => 60, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
            'Brakes' => ['level' => 1, 'start' => 55, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
        ];
        $car = $this->pricedCar(200_000);
        $car[CarWearService::PARTS_MAP['Engine']['options']] = [];
        $partsLineAt = function (int $ctr) use ($parts, $car): array {
            $lines = $this->service->forCockpit(self::USER, $this->cockpit([
                'ctr' => $ctr,
                'car' => $car,
                'season_calendar' => [['race' => 10, 'track_name' => 'Gamma'], ['race' => 11, 'track_name' => 'Gamma']],
                'track_name' => 'Gamma',
                'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => $parts],
                'wear_advice' => $this->adviceAt($ctr, $parts),
            ]))['lines'];

            return array_column($lines, null, 'key')['parts'];
        };

        $seen = [];
        foreach ([0, 30, 60, 100] as $ctr) {
            $seen[$ctr] = $partsLineAt($ctr);
        }

        self::assertSame('Nothing to swap', $seen[0]['answer']);
        foreach ($seen as $line) {
            self::assertSame($seen[0], $line);
        }
    }

    public function testAStayPlanKeepsAPartThatOnlyEndsTheRaceInTheRed(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        // Engine 85 ends a race at 93 even at CTR 0: in the red, but short of 100%, so it stays on the car.
        $parts = [
            'Engine' => ['level' => 1, 'start' => 85, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
            'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
        ];

        $lines = $this->service->forCockpit(self::USER, $this->cockpit([
            'ctr' => 0,
            'car' => $this->pricedCar(100_000),
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma'], ['race' => 11, 'track_name' => 'Gamma']],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => $parts],
            'wear_advice' => $this->adviceAt(0, $parts),
        ]))['lines'];
        $byKey = array_column($lines, null, 'key');

        $plan = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? null;
        self::assertNotNull($plan);
        self::assertSame([], $plan['rows'][0]['replaced']);
        self::assertSame('Nothing to swap', $byKey['parts']['answer']);
    }

    public function testACalendarGapAtTheNextRaceGivesNoPlan(): void
    {
        $this->seedPromotionFixture();

        $lines = $this->service->forCockpit(self::USER, $this->cockpit(['season_calendar' => [
            ['race' => 9, 'track_name' => 'Testring'],
            ['race' => 11, 'track_name' => 'Testring'],
            ['race' => 12, 'track_name' => 'Testring'],
        ]]))['lines'];

        self::assertSame(self::AMATEUR_ENERGY_REASON, array_column($lines, null, 'key')['ctr']['reason']);
        self::assertNull($this->budgets->find(self::USER, self::SEASON));
    }

    public function testTheTyreLineShowsOnlyWhileUnsigned(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();
        $office = static fn (array $extra): array => ['seasonNb' => self::SEASON, 'raceNb' => 10] + $extra;
        $cases = [
            'unsigned, Pro' => [['office' => $office(['tyreSupplierId' => 0])], true],
            'unsigned, Master' => [['office' => $office(['tyreSupplierId' => 0]), 'division' => 'Master'], true],
            'office without tyreSupplierId' => [['office' => $office([])], false],
            'non-numeric tyreSupplierId' => [['office' => $office(['tyreSupplierId' => 'x'])], false],
            'already signed' => [['office' => $office(['tyreSupplierId' => 4])], false],
            'Amateur' => [['office' => $office(['tyreSupplierId' => 0]), 'division' => 'Amateur'], false],
            'no feed' => [['office' => $office(['tyreSupplierId' => 0]), 'tyre_suppliers' => []], false],
        ];

        foreach ($cases as $case => [$overrides, $shown]) {
            $card = $this->service->forCockpit(self::USER, $this->tyreCockpit($overrides));

            self::assertSame($shown, in_array('tyres', array_column($card['lines'], 'key'), true), $case);
            self::assertArrayHasKey('tyres', $card, $case);
            self::assertSame($shown, $card['tyres'] !== null, $case);
        }
    }

    public function testTheTyreLineSitsRightAfterTheObjectiveAndNamesTheSupplierAndItsPrice(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();

        $card = $this->service->forCockpit(self::USER, $this->tyreCockpit());

        self::assertSame(['objective', 'tyres'], array_slice(array_column($card['lines'], 'key'), 0, 2));
        $line = $card['lines'][1];
        $tyres = $card['tyres'];
        self::assertNotNull($tyres);
        self::assertSame('Sign ' . $tyres['pick'], $line['answer']);
        self::assertSame($tyres['figure'], $line['figure']);
        self::assertStringEndsWith(' a race', $tyres['figure']);
        self::assertSame('/engineer#engineer-tyres', $line['anchor']);
    }

    public function testThePanelCarriesPreformattedMoney(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();

        $tyres = $this->service->forCockpit(self::USER, $this->tyreCockpit())['tyres'];

        self::assertNotNull($tyres);
        self::assertSame(\App\Engineer\Money::short($tyres['cost']) . ' a race', $tyres['figure']);
        self::assertCount(4, $tyres['rows']);
        foreach ($tyres['rows'] as $row) {
            self::assertSame(\App\Engineer\Money::short($row['cost']), $row['per_race']);
            self::assertSame(\App\Engineer\Money::short($row['season_cost']), $row['season']);
        }
    }

    public function testTheTyreAdviceReadsTheStoredCorpusAndTheCalendarsTracks(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();

        $wet = $this->service->forCockpit(self::USER, $this->tyreCockpit())['tyres'];
        $this->db->exec('DELETE FROM race_telemetry');
        $dry = $this->service->forCockpit(self::USER, $this->tyreCockpit())['tyres'];

        self::assertNotNull($wet);
        self::assertNotNull($dry);
        self::assertNotSame(
            array_column($wet['rows'], 'total', 'name'),
            array_column($dry['rows'], 'total', 'name'),
        );
    }

    public function testTheCalendarTracksWearLabelChangesTheAdvice(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();
        $this->db->exec("INSERT INTO tracks (name, laps, distance, tyre_wear) VALUES ('Midway', 50, 250.0, 'Medium')");
        $calendar = [
            ['race' => 10, 'track_name' => 'Tyreton'],
            ['race' => 11, 'track_name' => 'Wetburg'],
            ['race' => 12, 'track_name' => 'Midway'],
        ];
        $rowsFor = function () use ($calendar): array {
            $tyres = $this->service->forCockpit(
                self::USER,
                $this->tyreCockpit(['season_calendar' => $calendar]),
            )['tyres'];
            self::assertNotNull($tyres);

            return array_column($tyres['rows'], 'total', 'name');
        };

        $before = $rowsFor();
        $this->db->exec("UPDATE tracks SET tyre_wear = 'Very High' WHERE name = 'Midway'");

        self::assertNotSame($before, $rowsFor());
    }

    public function testTheWetEdgeComesFromTheDriversTalentAgainstTheDivisionBaseline(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();

        $below = $this->service->forCockpit(self::USER, $this->tyreCockpit())['tyres'];
        $at = $this->service->forCockpit(
            self::USER,
            $this->tyreCockpit(['driver' => ['concentration' => 100, 'talent' => 193, 'experience' => 80]]),
        )['tyres'];

        self::assertNotNull($below);
        self::assertNotNull($at);
        self::assertFalse($below['wet_edge']);
        self::assertSame(90, $below['talent']);
        self::assertSame(193, $below['baseline']);
        self::assertTrue($at['wet_edge']);
    }

    public function testStaleDataReturnsNoTyreAdvice(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();

        $card = $this->service->forCockpit(self::USER, $this->tyreCockpit(), true);

        self::assertArrayHasKey('tyres', $card);
        self::assertNull($card['tyres']);
    }

    public function testAFailingCorpusReadIsLoggedAndOnlyTheTyreLineGoes(): void
    {
        $this->seedPromotionFixture();
        $this->seedTyreFixture();
        $failing = new class ($this->db) extends RaceTelemetryRepository {
            public function trackConditions(): array
            {
                throw new \PDOException('database is locked');
            }
        };
        $service = $this->engineer(telemetry: $failing);
        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        self::assertIsString($log);
        $prior = ini_set('error_log', $log);

        try {
            $card = $service->forCockpit(self::USER, $this->tyreCockpit());
        } finally {
            ini_set('error_log', $prior === false ? '' : $prior);
        }
        $logged = (string) file_get_contents($log);
        unlink($log);

        self::assertNull($card['tyres']);
        self::assertNotContains('tyres', array_column($card['lines'], 'key'));
        self::assertContains('cash', array_column($card['lines'], 'key'));
        self::assertStringContainsString('[Engineer] PDOException', $logged);
        self::assertStringNotContainsString('locked', $logged);
    }

    /**
     * @param int $canSign 1 while GPRO's contract window is open
     * @return array<string, mixed>
     */
    private function tyreFeed(int $canSign = 1): array
    {
        $suppliers = [];
        $rows = [
            ['Badyear', 4_800_000, 30, 1.0, 1.0, 5, 12],
            ['Dunnolop', 3_800_000, 28, 0.9, 0.7, 6, 10],
            ['Avonn', 2_900_000, 26, 0.6, 1.2, 3, 8],
            ['Contimental', 2_100_000, 33, 0.4, 0.5, 4, 14],
        ];
        foreach ($rows as $i => [$name, $cost, $peak, $dry, $rain, $durability, $warmup]) {
            $suppliers[] = [
                'id' => $i + 1, 'name' => $name, 'cost' => $cost, 'peakTemperature' => $peak,
                'dryPerformance' => $dry, 'rainPerformance' => $rain, 'durability' => $durability,
                'warmupDistance' => $warmup,
            ];
        }

        return ['canSignContract' => $canSign, 'suppliers' => $suppliers];
    }

    /** @param array<string, mixed> $overrides */
    private function tyreCockpit(array $overrides = []): array
    {
        return $this->cockpit($overrides + [
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'tyreSupplierId' => 0],
            'division' => 'Pro',
            'tyre_suppliers' => $this->tyreFeed(),
            'season_calendar' => [
                ['race' => 10, 'track_name' => 'Tyreton'],
                ['race' => 11, 'track_name' => 'Wetburg (Nowhere)'],
            ],
        ]);
    }

    private function seedTyreFixture(): void
    {
        foreach (['Tyreton' => 'High', 'Wetburg' => 'Low'] as $name => $wear) {
            $this->db->exec(
                "INSERT OR IGNORE INTO tracks (name, laps, distance) VALUES ('$name', 50, 250.0)"
            );
            $this->db->exec("UPDATE tracks SET tyre_wear = '$wear' WHERE name = '$name'");
        }
        $telemetry = new RaceTelemetryRepository($this->db);
        foreach ([['Tyreton', 0, 30.0, 1], ['Wetburg (Nowhere)', 1, 12.0, 2]] as [$track, $wet, $temp, $race]) {
            self::assertTrue($telemetry->insertIfNew([
                'season' => 99, 'race' => $race, 'level' => 'Pro', 'q1_time_ms' => 100_000 + $race,
                'track_name' => $track, 'was_wet' => $wet, 'avg_temp' => $temp, 'dnf' => 0, 'has_td' => 0,
            ]));
        }
    }

    public function testASignedContractPricesTheSeasonAtItsOwnCostBeforeRaceOne(): void
    {
        $this->seedPromotionFixture(self::SEASON - 1);
        $signed = fn (array $feed): array => $this->cockpit([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'tyreSupplierId' => 4],
            'division' => 'Pro',
            'tyre_suppliers' => $feed,
        ]);

        $this->service->forCockpit(self::USER, $signed([]));
        $lastSeasonsPrice = $this->budgets->find(self::USER, self::SEASON)['plan']['rows'] ?? [];
        $this->service->forCockpit(self::USER, $signed($this->tyreFeed()));
        $contractPrice = $this->budgets->find(self::USER, self::SEASON)['plan']['rows'] ?? [];

        self::assertNotSame([], $lastSeasonsPrice);
        self::assertLessThan($lastSeasonsPrice[0]['balance'], $contractPrice[0]['balance']);
    }

    public function testBeforeRaceOneTheTyreMoneyCheckReadsLastSeasonsTyreLine(): void
    {
        $this->seedPromotionFixture(self::SEASON - 1);
        $cockpit = fn (array $feed): array => $this->cockpit([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 1, 'tyreSupplierId' => 0],
            'division' => 'Pro',
            'tyre_suppliers' => $feed,
            'season_calendar' => [
                ['race' => 1, 'track_name' => 'Testring'],
                ['race' => 2, 'track_name' => 'Testring'],
            ],
        ]);
        $this->service->forCockpit(self::USER, $cockpit([]));
        $plan = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? null;
        self::assertNotNull($plan);
        // The most a race's tyres can cost over today's line with every row still on target.
        $last = array_key_last($plan['rows']);
        $room = PHP_INT_MAX;
        foreach ($plan['rows'] as $i => $row) {
            $target = $i === $last ? $plan['target'] : $plan['cushion'];
            $room = min($room, intdiv($row['balance'] - $target, $i + 1));
        }
        self::assertGreaterThan(0, $room);
        // Avonn costs last season's 20k tyre line plus that room: it only fits if that line is read.
        $feed = $this->tyreFeed();
        $feed['suppliers'][2]['cost'] = 20_000 + $room;

        $card = $this->service->forCockpit(self::USER, $cockpit($feed));

        self::assertSame([], $this->ledger->forSeason(self::USER, self::SEASON));
        $tyres = $card['tyres'];
        self::assertNotNull($tyres);
        self::assertTrue($tyres['finances_known']);
        self::assertSame(
            ['Avonn' => 'pick', 'Badyear' => 'out_price', 'Dunnolop' => 'out_price', 'Contimental' => 'out_dry'],
            array_column($tyres['rows'], 'verdict', 'name'),
        );
        self::assertContains('tyres', array_column($card['lines'], 'key'));
    }

    public function testOnceTheContractIsOnTheLedgerTheSignedPriceChangesNothing(): void
    {
        $this->seedPromotionFixture();
        $this->movement('Tyre supplier', -2_100_000 + 20_000, 9);
        $signed = fn (array $feed): array => $this->cockpit([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'tyreSupplierId' => 4],
            'division' => 'Pro',
            'tyre_suppliers' => $feed,
        ]);

        $this->service->forCockpit(self::USER, $signed([]));
        $withoutFeed = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? null;
        $this->service->forCockpit(self::USER, $signed($this->tyreFeed()));
        $withFeed = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? null;

        self::assertNotNull($withoutFeed);
        self::assertSame($withoutFeed, $withFeed);
    }

    /** The contract runs to the season's end, so the whole plan is made with its price already in every race. */
    public function testTheUnsignedPickIsPaidInEveryRaceOfThePlan(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $planner = $this->recorder();
        $service = $this->engineer(planner: $planner);

        $tyres = $service->forCockpit(self::USER, [
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'tyreSupplierId' => 0],
            'division' => 'Pro',
            'tyre_suppliers' => $this->cheapTyreFeed(),
        ] + $this->upgradeCockpit(30))['tyres'];

        self::assertNotNull($tyres);
        self::assertTrue($tyres['finances_known']);
        $extra = $tyres['cost'] - 20_000;
        self::assertGreaterThan(0, $extra);
        $last = $planner->asked[array_key_last($planner->asked)];
        self::assertSame($planner->asked[0]->committed + $extra, $last->committed);
        self::assertSame($last->committed, $this->savedPlan()['cushion']);
    }

    public function testAnUnaffordablePickLeavesNoEnvelopeForUpgrades(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $unsigned = fn (array $feed): array => [
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'tyreSupplierId' => 0],
            'division' => 'Pro',
            'tyre_suppliers' => $feed,
        ] + $this->upgradeCockpit(30);

        $this->service->forCockpit(self::USER, $unsigned([]));
        $before = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? [];
        $tyres = $this->service->forCockpit(self::USER, $unsigned($this->tyreFeed()))['tyres'];
        $after = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? [];

        self::assertNotNull($tyres);
        self::assertSame('budget_short', $tyres['reason']);
        self::assertGreaterThan(0, $before['envelope']);
        self::assertSame(0, $after['envelope']);
        self::assertSame(0, $after['upgrades']);
    }

    /** @return array<string, mixed> the fixture feed at prices this season's budget can pay */
    private function cheapTyreFeed(): array
    {
        $feed = $this->tyreFeed();
        foreach ($feed['suppliers'] as $i => $supplier) {
            $feed['suppliers'][$i]['cost'] = intdiv($supplier['cost'], 100);
        }

        return $feed;
    }

    public function testAFailedPlanSaveIsLoggedAndTheLinesStillCome(): void
    {
        $this->seedPromotionFixture();
        $failing = new class ($this->db) extends SeasonBudgetRepository {
            public function save(int $userId, int $season, int $race, array $plan): void
            {
                throw new \PDOException('database is locked');
            }
        };
        $service = $this->engineer($failing);
        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        self::assertIsString($log);
        $prior = ini_set('error_log', $log);

        try {
            $lines = $service->forCockpit(self::USER, $this->cockpit())['lines'];
        } finally {
            ini_set('error_log', $prior === false ? '' : $prior);
        }
        $logged = (string) file_get_contents($log);
        unlink($log);

        self::assertStringStartsWith('Season ends on about', array_column($lines, null, 'key')['cash']['answer']);
        self::assertStringContainsString('[Engineer] PDOException', $logged);
        self::assertStringNotContainsString('locked', $logged);
    }

    public function testDoneFlagsReachTheBrief(): void
    {
        $this->seedPromotionFixture();

        $result = $this->service->forCockpit(self::USER, $this->cockpit([
            'office' => $this->office(['doneCarRepair' => '1', 'doneTesting' => '100', 'doneDriTrain' => '1']),
            'car' => $this->pricedCar(200_000),
        ]));
        $byKey = array_column($result['lines'], null, 'key');

        self::assertTrue($result['car_updated']);
        self::assertSame('Car updated', $byKey['parts']['answer']);
        self::assertSame('Testing done this race', $byKey['testing']['answer']);
        self::assertSame('Driver trained this race', $byKey['training']['answer']);
        self::assertArrayNotHasKey('upgrades', $byKey);
        self::assertSame(0, $this->savedPlan()['upgrades']);
    }

    public function testOnlyAnAffirmativeFlagMeansDone(): void
    {
        $this->seedPromotionFixture();

        foreach (['0', 0, null, 'missing', 'no', false] as $flag) {
            $office = $this->office($flag === 'missing' ? [] : ['doneCarRepair' => $flag]);
            $result = $this->service->forCockpit(self::USER, $this->cockpit([
                'office' => $office,
                'car' => $this->pricedCar(200_000),
            ]));
            $parts = array_column($result['lines'], null, 'key')['parts']['answer'] ?? null;

            self::assertNotSame('Car updated', $parts, var_export($flag, true));
            self::assertFalse($result['car_updated'], var_export($flag, true));
        }

        $result = $this->service->forCockpit(self::USER, $this->cockpit([
            'office' => $this->office(['doneCarRepair' => 1]),
            'car' => $this->pricedCar(200_000),
        ]));
        self::assertTrue($result['car_updated']);
    }

    public function testAStaleCockpitStillReportsTheCarUpdatedKey(): void
    {
        $result = $this->service->forCockpit(self::USER, $this->cockpit(), true);

        self::assertFalse($result['car_updated']);
    }

    public function testALockedCarWithAPastLimitPartAdvisesCtrZero(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $engine = ['level' => 1, 'start' => 95, 'est' => 40.0, 'end' => 135.0, 'track_base' => 8.0];
        $brakes = ['level' => 5, 'start' => 10, 'est' => 15.0, 'end' => 25.0, 'track_base' => 8.0];

        $lines = $this->service->forCockpit(self::USER, $this->cockpit([
            'office' => $this->office(['doneCarRepair' => '1', 'cash' => 20_000_000]),
            'ctr' => 100,
            'car' => $this->pricedCar(200_000),
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma'], ['race' => 11, 'track_name' => 'Gamma']],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => ['Engine' => $engine, 'Brakes' => $brakes]],
        ]))['lines'];
        $byKey = array_column($lines, null, 'key');

        self::assertSame('CTR 0', $byKey['ctr']['answer']);
        self::assertSame(
            'Engine reaches 100 % and the car is already updated: CTR 0 keeps the wear lowest',
            $byKey['ctr']['reason'],
        );
        self::assertSame('Car updated', $byKey['parts']['answer']);
        self::assertSame(
            'Engine reaches 100 % on lap 32 of 50: smokes about 19 laps; no more changes until the next race',
            $byKey['parts']['reason'],
        );
        self::assertSame('amber', $byKey['parts']['tone']);
    }

    public function testALockedStayCarWithAPartInTheRedIsNotFlagged(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        // Engine 85 ends a race at 93 even at CTR 0: in the red, but short of 100%, so nothing is stuck.
        $engine = ['level' => 1, 'start' => 85, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0];
        $brakes = ['level' => 5, 'start' => 10, 'est' => 15.0, 'end' => 25.0, 'track_base' => 8.0];

        $byKey = array_column($this->service->forCockpit(self::USER, $this->cockpit([
            'office' => $this->office(['doneCarRepair' => '1', 'cash' => 20_000_000]),
            'ctr' => 100,
            'car' => $this->pricedCar(200_000),
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma']],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => ['Engine' => $engine, 'Brakes' => $brakes]],
        ]))['lines'], null, 'key');

        self::assertStringNotContainsString('already updated', $byKey['ctr']['reason']);
        self::assertSame('ink', $byKey['parts']['tone']);
        self::assertSame('One update per race; the plan reads the car as it is now', $byKey['parts']['reason']);
    }

    public function testALockedCarWithoutAnOutlookStillSaysCarUpdated(): void
    {
        $lines = $this->service->forCockpit(99, $this->cockpit([
            'office' => $this->office(['doneCarRepair' => '1']),
        ]))['lines'];

        self::assertSame('Car updated', array_column($lines, null, 'key')['parts']['answer']);
    }

    public function testALockedCarChangesNothingThisRace(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();

        $this->service->forCockpit(self::USER, $this->followCockpit(
            ['Engine' => [1, 88], 'Brakes' => [1, 10]],
            5_000_000,
            ['doneCarRepair' => '1'],
        ));

        self::assertSame([], $this->savedPlan()['rows'][0]['replaced']);
        self::assertSame(0, $this->savedPlan()['upgrades']);
    }

    public function testThePartsLineNamesTheLevelTheSavedPlanFits(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');

        $lines = $this->service->forCockpit(
            self::USER,
            $this->followCockpit(['Engine' => [2, 95], 'Brakes' => [1, 10]], 5_000_000),
        )['lines'];

        $engine = array_column($this->savedPlan()['rows'][0]['replaced'], null, 'part')['Engine'] ?? null;
        self::assertNotNull($engine);
        $byKey = array_column($lines, null, 'key');
        self::assertStringContainsString(
            'L' . $engine['level'],
            ($byKey['parts']['answer'] ?? '') . ' ' . ($byKey['upgrades']['answer'] ?? ''),
        );
    }

    /** @param array<string, int> $levels */
    private function storeRace(int $race, array $levels, int $season = self::SEASON): void
    {
        $parts = [];
        foreach ($levels as $label => $level) {
            $parts[] = ['label' => $label, 'level' => $level];
        }
        $this->db->prepare(
            "INSERT INTO user_race_history (user_id, season, race, level, parts_json)
             VALUES (:u, :s, :r, 'Amateur', :p)"
        )->execute([
            ':u' => self::USER, ':s' => $season, ':r' => $race, ':p' => json_encode($parts, JSON_THROW_ON_ERROR),
        ]);
    }

    /** Stay is measured against the car the season began with, however often the plan is made again. */
    public function testStayHoldsTheCarTheSeasonBeganWith(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        $this->storeRace(17, ['Engine' => 3, 'Brakes' => 2], self::SEASON - 1);
        $this->storeRace(8, ['Engine' => 3, 'Brakes' => 1]);
        $this->storeRace(9, ['Engine' => 1, 'Brakes' => 1]);

        $raced = $this->askedFor($this->followCockpit(['Engine' => [1, 20], 'Brakes' => [1, 50]], 5_000_000))->raced;

        self::assertSame(['Engine' => 3, 'Brakes' => 2], $raced->held);
        self::assertSame([8, 9], array_column($raced->since, 'race'));
        self::assertSame(['Engine' => 2.0, 'Brakes' => 1.0], $raced->usual);
    }

    /** A push that ends leaves the car it built: from there on that is the one Stay holds. */
    public function testStayAfterAPushHoldsTheCarThePushBuilt(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->storeRace(8, ['Engine' => 1, 'Brakes' => 1]);
        $this->storeRace(9, ['Engine' => 3, 'Brakes' => 2]);
        $state = ['Engine' => [3, 20], 'Brakes' => [2, 50]];

        $this->service->pin(self::USER, self::SEASON, 'promote');
        $asked = $this->followCockpit($state, 5_000_000);
        $asked['office']['raceNb'] = 9;
        $asked['season_calendar'] = [['race' => 9, 'track_name' => 'Gamma'], ...$asked['season_calendar']];
        $this->service->forCockpit(self::USER, $asked);
        self::assertSame([9 => 'promote'], $this->savedPlan()['objectives']);

        $this->service->pin(self::USER, self::SEASON, 'stay');
        $raced = $this->askedFor($this->followCockpit($state, 5_000_000))->raced;

        self::assertSame(['Engine' => 3, 'Brakes' => 2], $raced->held);
        self::assertSame([], $raced->since);
        self::assertSame([9 => 'promote', 10 => 'stay'], $this->savedPlan()['objectives']);
    }

    /** The car bought as advised, the next look at the same weekend plans the same season. */
    public function testFollowingTheAdviceKeepsThePlan(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $this->paceTrack('Gamma', 5.0, 200.0);
        $this->service->pin(self::USER, self::SEASON, 'stay');
        $this->storeRace(9, ['Engine' => 2, 'Brakes' => 1]);
        $state = ['Engine' => [2, 95], 'Brakes' => [1, 50]];

        $this->service->forCockpit(self::USER, $this->followCockpit($state, 5_000_000));
        $advised = $this->savedPlan();
        $first = $advised['rows'][0];
        self::assertSame(5_000_000 - $first['repairs'] - $first['running'] + $first['income'], $first['balance']);

        foreach ($first['replaced'] as $swap) {
            $start = $swap['kind'] === 'free_downgrade' ? (int) floor(95 * 0.85) : 0;
            $state[$swap['part']] = [$swap['level'], $start];
        }
        $this->service->forCockpit(self::USER, $this->followCockpit(
            $state,
            5_000_000 - $first['repairs'],
            ['doneCarRepair' => '1'],
        ));
        $followed = $this->savedPlan();

        self::assertNotSame([], $first['replaced']);
        self::assertEqualsWithDelta($advised['ctr'], $followed['ctr'], 1);
        self::assertEqualsWithDelta($advised['end'], $followed['end'], 100_000);
    }

    /**
     * The Promote push fixture: an Engine at $200k and Brakes at 10 % over two Gamma races.
     *
     * @param array<string, mixed> $engine
     * @param array<string, mixed> $office
     * @return array<string, mixed>
     */
    private function pushCockpit(array $engine, array $office = []): array
    {
        $parts = [
            'Engine' => $engine,
            'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
        ];
        $car = $this->pricedCar(200_000);
        $car[CarWearService::PARTS_MAP['Engine']['wear']] = $engine['start'];
        $car[CarWearService::PARTS_MAP['Brakes']['wear']] = 10;

        return $this->cockpit([
            'office' => $this->office($office),
            'ctr' => 0,
            'car' => $car,
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma'], ['race' => 11, 'track_name' => 'Gamma']],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => $parts],
            'wear_advice' => $this->adviceAt(0, $parts),
            'track_pha' => ['power' => 5, 'handling' => 3, 'acceleration' => 2],
            'car_pha' => ['power' => 80, 'handling' => 80, 'acceleration' => 80],
            'group_car_levels' => [],
            'training_wear' => [],
        ]);
    }

    /**
     * A Stay car over three Gamma races: Engine and Brakes at the given level and start wear. The Engine offers
     * a free downgrade to L1 at 30 %, a new L1 for $100k and a new L2 for $400k; the Brakes a new L1 ($200k
     * unless given) and an L2 upgrade for $150k. The car is 2nd of 10 in its group, so Stay may take the free
     * downgrade.
     *
     * @param array{Engine: array{int, int}, Brakes: array{int, int}} $state part => [level, start]
     * @param array<string, mixed> $office
     * @return array<string, mixed>
     */
    private function followCockpit(
        array $state,
        int $cash,
        array $office = [],
        string $division = 'Amateur',
        int $brakesPrice = 200_000,
    ): array {
        $map = CarWearService::PARTS_MAP;
        $car = $this->pricedCar(100_000);
        $car[$map['Brakes']['options']][0]['value']['cost'] = $brakesPrice;
        $car[$map['Engine']['options']][] = ['value' => ['value' => 1, 'cost' => 400_000], 'newLvl' => '2'];
        $car[$map['Engine']['options']][] = ['value' => ['value' => -1, 'cost' => 0], 'newLvl' => '1', 'newWear' => '30'];
        $car[$map['Brakes']['options']][] = ['value' => ['value' => 1, 'cost' => 150_000], 'newLvl' => '2'];
        $parts = [];
        foreach ($state as $label => [$level, $start]) {
            $car[$map[$label]['lvl']] = $level;
            $car[$map[$label]['wear']] = $start;
            $parts[$label] = ['level' => $level, 'start' => $start, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0];
        }
        $managers = [];
        for ($rank = 0; $rank < 10; $rank++) {
            $managers[] = ['IDM' => $rank === 1 ? 7 : 100 + $rank, 'carLevel' => 5, 'carLevelRank' => $rank];
        }
        $demand = ['power' => 5, 'handling' => 3, 'acceleration' => 2];

        return $this->cockpit([
            'office' => $this->office(['cash' => $cash] + $office),
            'division' => $division,
            'ctr' => 0,
            'car' => $car,
            'money_levels' => ['managers' => $managers],
            'season_calendar' => [
                ['race' => 10, 'track_name' => 'Gamma'] + $demand,
                ['race' => 11, 'track_name' => 'Gamma'] + $demand,
                ['race' => 12, 'track_name' => 'Gamma'] + $demand,
            ],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => $parts],
            'wear_advice' => $this->adviceAt(0, $parts),
            'track_pha' => ['power' => 5, 'handling' => 3, 'acceleration' => 2],
            'car_pha' => ['power' => 80, 'handling' => 80, 'acceleration' => 80],
            'group_car_levels' => [],
            'training_wear' => [],
        ]);
    }

    /** The report behind this planner: smoke and swaps judged as if the advised test put no wear on the car. */
    public function testATestTheManagerChoosesIsOnThePartsTheSwapsAreJudgedOn(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $this->service->pin(self::USER, self::SEASON, 'stay');
        $lines = function (?string $choice): array {
            $choice === null
                ? $this->choices->clear(self::USER, self::SEASON, 10, 'testing')
                : $this->choices->save(self::USER, self::SEASON, 10, 'testing', $choice);

            return array_column($this->service->forCockpit(
                self::USER,
                $this->testingCockpit($this->testedParts(88, 10), ['training_laps' => 0, 'testing_laps_left' => 100]),
            )['lines'], null, 'key');
        };

        $tested = $lines('do');
        self::assertStringStartsWith('Test at Silverstone', $tested['testing']['answer']);
        self::assertStringContainsString(
            'Engine',
            ($tested['parts']['answer'] ?? '') . ($tested['smoke']['answer'] ?? '')
                . ($tested['upgrades']['answer'] ?? ''),
        );

        $declined = $lines('skip');
        self::assertSame('Skip testing at Silverstone', $declined['testing']['answer']);
        self::assertSame('Nothing to swap', $declined['parts']['answer']);
    }

    public function testWithoutAPlanDeclinedTestingReclassifiesTheForcedSwaps(): void
    {
        $this->seedLowWearTrack();
        $this->choices->save(99, self::SEASON, 10, 'testing', 'skip');

        // No stored season for user 99, so no plan: the parts line reads the Cockpit's forced swaps.
        $lines = $this->service->forCockpit(99, $this->testingCockpit(
            $this->testedParts(90, 10, 10.0),
            ['swap_plan' => ['cost' => 100_000]],
        ))['lines'];
        $byKey = array_column($lines, null, 'key');

        self::assertSame('Nothing to swap', $byKey['parts']['answer']);
    }

    public function testRookieNeverCountsTestingWear(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $rowFor = function (float $training): array {
            $this->service->forCockpit(self::USER, $this->testingCockpit(
                $this->testedParts(90, 10, $training),
                ['division' => 'Rookie', 'menu' => ['IDM' => 7, 'cash' => 50_000_000]],
            ));
            $plan = $this->budgets->find(self::USER, self::SEASON)['plan'] ?? null;
            self::assertIsArray($plan);

            return ['ctr' => $plan['ctr'], 'row' => $plan['rows'][0]];
        };

        $withLaps = $rowFor(8.0);

        self::assertSame($rowFor(0.0), $withLaps);
    }

    public function testAnyTestingLapsRunMeanTheSessionRan(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $answerAt = fn (string $laps, int $extra): string => array_column($this->service->forCockpit(
            self::USER,
            $this->testingCockpit($this->testedParts(10, 10), [
                'office' => $this->office(['doneTesting' => $laps]),
                'training_laps' => $extra,
                'testing_laps_left' => 100 - (int) $laps,
            ]),
        )['lines'], null, 'key')['testing']['answer'];

        self::assertStringEndsWith('testing at Silverstone', $answerAt('0', 0));
        // GPRO counts the laps run; a session cut short at 34 has still been paid for.
        self::assertSame('Testing done this race', $answerAt('34', 0));
        // Laps set after it are the manager's own second session.
        self::assertStringContainsString('est at Silverstone', $answerAt('34', 20));
    }

    public function testATestBlockedByWearIsPlannedAfterTheUpdate(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $this->choices->save(self::USER, self::SEASON, 10, 'testing', 'do');

        $byKey = array_column($this->service->forCockpit(
            self::USER,
            $this->testingCockpit($this->testedParts(10, 92)),
        )['lines'], null, 'key');

        self::assertSame('Update the car, then test at Silverstone', $byKey['testing']['answer']);
        self::assertStringContainsString(
            'Brakes',
            ($byKey['parts']['answer'] ?? '') . ($byKey['upgrades']['answer'] ?? ''),
        );
    }

    public function testChoiceForAnotherRaceIsIgnoredByTheBrief(): void
    {
        $this->seedPromotionFixture();
        $this->seedLowWearTrack();
        $this->choices->save(self::USER, self::SEASON, 8, 'testing', 'do');
        $testingAt = function (int $raceNb): array {
            $lines = $this->service->forCockpit(self::USER, $this->testingCockpit($this->testedParts(10, 10), [
                'office' => ['seasonNb' => self::SEASON, 'raceNb' => $raceNb],
                'season_calendar' => [
                    ['race' => 8, 'track_name' => 'Delta'],
                    ['race' => 9, 'track_name' => 'Delta'],
                    ['race' => 10, 'track_name' => 'Delta'],
                ],
            ]))['lines'];

            return array_column($lines, null, 'key')['testing'];
        };

        $choice = $testingAt(9)['choice'] ?? null;
        self::assertIsArray($choice);
        self::assertNull($choice['chosen']);
        self::assertSame(9, $choice['race']);
        self::assertSame('do', ($testingAt(8)['choice'] ?? [])['chosen'] ?? null);
    }

    public function testALockedCarWithoutAPlanIsBlockedByAPartTheCockpitWouldSwap(): void
    {
        $this->seedLowWearTrack();
        $parts = [
            'Engine' => ['level' => 1, 'start' => 10, 'training' => 0.0, 'race' => 0.5, 'track_base' => 0.5,
                'est' => 0.5, 'end' => 10.5],
            'Brakes' => ['level' => 1, 'start' => 95, 'training' => 0.0, 'race' => 6.0, 'track_base' => 6.0,
                'est' => 6.0, 'end' => 101.0],
        ];

        // No stored season for user 99, so no plan; the car update is spent, so the Brakes stay on the car.
        $lines = $this->service->forCockpit(99, $this->testingCockpit($parts, [
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10, 'doneCarRepair' => '1'],
        ]))['lines'];
        $testing = array_column($lines, null, 'key')['testing'];

        self::assertSame('Testing blocked', $testing['answer']);
        self::assertSame('Brakes at 95 %; GPRO allows no testing above 90 %', $testing['reason']);
    }

    public function testAnUnlockWithoutAPlanIsBlocked(): void
    {
        $this->seedLowWearTrack();
        $this->service->pin(99, self::SEASON, 'promote');

        // No stored season for user 99: no plan, so nothing weighs a swap that would open the session.
        $lines = $this->service->forCockpit(99, $this->testingCockpit(
            $this->testedParts(10, 92),
            ['menu' => ['IDM' => 7, 'cash' => 50_000_000]],
        ))['lines'];
        $byKey = array_column($lines, null, 'key');

        self::assertSame('Testing blocked', $byKey['testing']['answer']);
        self::assertSame(
            'Brakes at 92 %; GPRO allows no testing above 90 %',
            $byKey['testing']['reason'],
        );
        self::assertArrayNotHasKey('choice', $byKey['testing']);
        self::assertStringNotContainsString('Brakes', $byKey['parts']['answer']);
    }

    /** Delta wears every part by 0.5 a race at CTR 0, so a part's start decides whether it is forced. */
    private function seedLowWearTrack(): void
    {
        $columns = array_column(CarWearService::PARTS_MAP, 'db');
        $this->db->exec(
            "INSERT INTO tracks (name, laps, distance, " . implode(', ', $columns) . ")
             VALUES ('Delta', 50, 250.0, " . implode(', ', array_fill(0, count($columns), '0.5')) . ')'
        );
    }

    /**
     * Engine and Brakes at their start wear, with $training of testing wear on the Engine as the Cockpit
     * projects it.
     *
     * @return array<string, array<string, mixed>>
     */
    private function testedParts(int $engine, int $brakes, float $training = 0.0): array
    {
        $part = static fn (int $start, float $training): array => [
            'level' => 1,
            'start' => $start,
            'training' => $training,
            'race' => 0.5,
            'track_base' => 0.5,
            'est' => round($training + 0.5, 1),
            'end' => round($start + $training + 0.5, 1),
        ];

        return ['Engine' => $part($engine, $training), 'Brakes' => $part($brakes, 0.0)];
    }

    /**
     * An open session at Silverstone over Delta, with the Cockpit's advice classified from $parts.
     *
     * @param array<string, array<string, mixed>> $parts
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function testingCockpit(array $parts, array $extra = []): array
    {
        /** @var array<string, array{start: int|float, est: int|float, end: int|float, level?: int}> $parts */
        return $this->cockpit(array_merge([
            'ctr' => 0,
            'car' => $this->pricedCar(100_000),
            'season_calendar' => [['race' => 10, 'track_name' => 'Delta'], ['race' => 11, 'track_name' => 'Delta']],
            'track_name' => 'Delta',
            'wear' => ['track_name' => 'Delta', 'laps' => 50, 'parts' => $parts],
            'wear_advice' => (new WearAdvisorService())->classify($parts),
            'track_pha' => ['power' => 5, 'handling' => 3, 'acceleration' => 2],
            'car_pha' => ['power' => 80, 'handling' => 80, 'acceleration' => 80],
            'group_car_levels' => [],
            'training_wear' => array_map(static fn (array $p): float => (float) ($p['training'] ?? 0), $parts),
            'training_laps' => 100,
            'testing_open' => true,
            'testing_track' => 'Silverstone',
            'testing_targets' => [[
                'offset' => 3, 'season' => 'current', 'race' => 13, 'track_id' => 1, 'track_name' => 'Delta',
                'power' => 1, 'handling' => 1, 'acceleration' => 1,
            ]],
        ], $extra));
    }

    /**
     * A Stay cockpit whose Engine must be replaced before the next race, priced at $100k for a fresh L1.
     *
     * @param array<string, array<string, mixed>> $parts
     * @return array<string, mixed>
     */
    private function swapCockpit(array $parts): array
    {
        return [
            'ctr' => 0,
            'car' => $this->pricedCar(100_000),
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma'], ['race' => 11, 'track_name' => 'Gamma']],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => $parts],
            'wear_advice' => $this->adviceAt(0, $parts),
            'track_pha' => ['power' => 5, 'handling' => 3, 'acceleration' => 2],
            'car_pha' => ['power' => 80, 'handling' => 80, 'acceleration' => 80],
            'group_car_levels' => [],
            'training_wear' => [],
        ];
    }

    /** @return array{swap: list<array<string, mixed>>, risky: list<mixed>, watch: list<mixed>, headline: string} */
    private function swapAt100(): array
    {
        return [
            'swap' => [['part' => 'Engine', 'level' => 5, 'start' => 60, 'est' => 50.0, 'end' => 110.0]],
            'risky' => [], 'watch' => [], 'headline' => '',
        ];
    }

    /** @return array{swap: list<array<string, mixed>>, risky: list<mixed>, watch: list<mixed>, headline: string} */
    private function noSwap(): array
    {
        return ['swap' => [], 'risky' => [], 'watch' => [], 'headline' => ''];
    }

    /**
     * @param array<string, mixed> $advice
     * @return array<string, mixed>
     */
    private function stayCtrLine(int $ctr, array $advice): array
    {
        $lines = $this->service->forCockpit(self::USER, $this->cockpit([
            'ctr' => $ctr,
            'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => [
                'Engine' => ['level' => 1, 'start' => 60, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
                'Brakes' => ['level' => 1, 'start' => 10, 'est' => 0.0, 'end' => 0.0, 'track_base' => 3.0],
            ]],
            'wear_advice' => $advice,
        ]))['lines'];

        return array_column($lines, null, 'key')['ctr'];
    }

    /**
     * @return array<string, mixed>
     */
    private function savedPlan(): array
    {
        return $this->budgets->find(self::USER, self::SEASON)['plan'] ?? [];
    }

    private function paceTrack(string $name, float $lapLength, float $avgSpeed): void
    {
        $this->db->prepare(
            "INSERT INTO tracks (name, laps, lap_length, avg_speed, distance, fuel_per_lap, fuel_per_lap_wet, boost_dry,
                boost_wet, overtaking, grip, tyre_wear, pit_time, wear_engine, wear_brakes, wear_electronics)
             VALUES (:name, 50, :lap, :speed, 250.0, 2.0, 3.0, 0.3, 0.4, 'Normal', 'Normal', 'Normal', 20.0, 40, 30, 10)
             ON CONFLICT(name) DO UPDATE SET lap_length = excluded.lap_length, avg_speed = excluded.avg_speed"
        )->execute([':name' => $name, ':lap' => $lapLength, ':speed' => $avgSpeed]);
    }

    public function testShortCashLetsTheLateSmokerSmokeAndSwapsTheEarlyOne(): void
    {
        $this->seedPromotionFixture();
        $this->seedSmokeTrack();
        $this->service->pin(self::USER, self::SEASON, 'stay');

        $byKey = array_column($this->service->forCockpit(
            self::USER,
            $this->smokeCockpit(99, 93, ['cash' => 1_100_000]),
        )['lines'], null, 'key');

        self::assertSame('Let the Brakes smoke this race', $byKey['smoke']['answer'] ?? null);
        self::assertStringStartsWith('Brakes reaches 100 % on lap 44 of 50', $byKey['smoke']['reason']);
        self::assertStringStartsWith('Swap Engine', $byKey['parts']['answer'] ?? '');
        self::assertStringNotContainsString('Brakes', $byKey['parts']['answer']);
        self::assertSame('car', $byKey['smoke']['step']);
    }

    private function seedSmokeTrack(): void
    {
        $this->seedWearTracks();
        $this->paceTrack('Gamma', 5.0, 200.0);
    }

    /**
     * Engine and Brakes at level 2, which wears 8 % a race on Gamma at any CTR, each replaced for $1M, over
     * races 10 and 11 on a paced Gamma.
     *
     * @param array<string, mixed> $office
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function smokeCockpit(int $engine, int $brakes, array $office = [], array $extra = []): array
    {
        $parts = [
            'Engine' => ['level' => 2, 'start' => $engine, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
            'Brakes' => ['level' => 2, 'start' => $brakes, 'est' => 0.0, 'end' => 0.0, 'track_base' => 8.0],
        ];
        $car = $this->pricedCar(1_000_000);
        foreach ($parts as $label => $part) {
            $car[CarWearService::PARTS_MAP[$label]['lvl']] = 2;
            $car[CarWearService::PARTS_MAP[$label]['wear']] = $part['start'];
            $car[CarWearService::PARTS_MAP[$label]['options']][0]['newLvl'] = '2';
        }

        return $this->cockpit(array_merge([
            'office' => $this->office($office),
            'ctr' => 0,
            'car' => $car,
            'season_calendar' => [['race' => 10, 'track_name' => 'Gamma'], ['race' => 11, 'track_name' => 'Gamma']],
            'track_name' => 'Gamma',
            'wear' => ['track_name' => 'Gamma', 'laps' => 50, 'parts' => $parts],
            'wear_advice' => $this->adviceAt(0, $parts),
            'track_pha' => ['power' => 5, 'handling' => 3, 'acceleration' => 2],
            'car_pha' => ['power' => 80, 'handling' => 80, 'acceleration' => 80],
            'group_car_levels' => [],
            'training_wear' => [],
        ], $extra));
    }

    public function testOfficeEnergyAndQ2ReachThePlan(): void
    {
        $this->seedPromotionFixture();
        $planner = $this->recorder();
        $capWith = function (string $energy, string $doneQ2) use ($planner): int {
            $this->engineer(planner: $planner)->forCockpit(self::USER, $this->cockpit([
                'office' => $this->office(['driEnergy' => $energy, 'doneQ2' => $doneQ2]),
            ]));

            return $planner->asked[array_key_last($planner->asked)]->energyCap;
        };

        // An empty corpus leaves the division's estimate, whatever energy the driver starts on.
        self::assertSame(35, $capWith('50', '1'));
        self::assertSame(35, $capWith('50', '0'));
    }

    /** Prizes, places and part of the wear rules follow the division: without it nothing is planned. */
    public function testAnUnknownDivisionGivesNoPlan(): void
    {
        $this->seedPromotionFixture();

        $card = $this->service->forCockpit(self::USER, $this->cockpit(['division' => null]));

        self::assertNull($this->budgets->find(self::USER, self::SEASON));
        self::assertSame([], $card['options']);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function office(array $extra = []): array
    {
        return ['seasonNb' => self::SEASON, 'raceNb' => 10] + $extra;
    }

    /** @param array<string, mixed> $overrides */
    private function cockpit(array $overrides = []): array
    {
        return array_merge([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 10],
            'menu' => ['IDM' => 7, 'cash' => 5_000_000],
            'money_levels' => ['managers' => [['IDM' => 7, 'carLevelRank' => 2]]],
            'division' => 'Amateur',
            'car' => [],
            'driver' => ['concentration' => 100, 'talent' => 90, 'experience' => 80],
            'wear' => ['track_name' => 'Testring', 'laps' => 50, 'parts' => [
                'Engine' => ['level' => 5, 'start' => 10, 'est' => 20.0, 'end' => 30.0, 'track_base' => 40.0],
                'Brakes' => ['level' => 5, 'start' => 10, 'est' => 15.0, 'end' => 25.0, 'track_base' => 30.0],
            ]],
            'wear_advice' => ['swap' => [], 'risky' => [], 'watch' => [], 'headline' => ''],
            'swap_plan' => null,
            'training_picks' => [],
            'testing_targets' => [],
            'testing_open' => false,
            'season_calendar' => [
                ['race' => 9, 'track_name' => 'Testring'],
                ['race' => 10, 'track_name' => 'Testring'],
            ],
            'track_name' => 'Testring',
            'weather' => ['q1_wet' => false, 'q2_wet' => false, 'race_rain_avg' => 0.0, 'race_start_wet' => false],
            'setup_stale' => false,
            'ctr' => 30,
        ], $overrides);
    }

    private function seedWearTracks(): void
    {
        $columns = array_column(CarWearService::PARTS_MAP, 'db');
        $insert = $this->db->prepare(
            'INSERT INTO tracks (name, laps, distance, ' . implode(', ', $columns) . ')
             VALUES (:name, 50, 250.0, ' . implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)) . ')'
        );
        $heavy = ['Alpha' => 'wear_engine', 'Beta' => 'wear_brakes'];
        foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
            $params = [':name' => $name];
            foreach ($columns as $column) {
                $params[':' . $column] = match (true) {
                    ($heavy[$name] ?? null) === $column => 20.0,
                    isset($heavy[$name]) => 5.0,
                    default => 8.0,
                };
            }
            $insert->execute($params);
        }
    }

    /** @return array<string, mixed> level 1 parts, an engine ten times the price of any other */
    private function pricedCar(int $enginePrice = 10_000_000): array
    {
        $car = [];
        foreach (CarWearService::PARTS_MAP as $label => $map) {
            $car[$map['lvl']] = 1;
            $car[$map['wear']] = 0;
            $car[$map['options']] = [
                ['value' => ['value' => 1, 'cost' => $label === 'Engine' ? $enginePrice : 1_000_000], 'newLvl' => '1'],
            ];
        }

        return $car;
    }

    private function seedPromotionFixture(int $season = self::SEASON): void
    {
        $this->standing(9, 2, 60, $season);
        $this->weekends->save([
            'user_id' => self::USER, 'season' => $season, 'race' => 9, 'source' => 'snapshot',
            'driver_json' => json_encode(['salary' => 100_000], JSON_THROW_ON_ERROR),
            'td_json' => null,
            'staff_json' => json_encode(['salary' => 50_000], JSON_THROW_ON_ERROR),
            'facilities_json' => null, 'car_json' => null,
            'cash' => 5_000_000, 'pts' => 60, 'pos' => 2,
        ]);
        foreach ([8, 9] as $race) {
            $this->movement('Sponsor Acme', 300_000, $race, $season);
            $this->movement('Race ' . $race . ' finish position', 100_000, $race, $season);
            $this->movement('Facilities upkeep', -50_000, $race, $season);
            $this->movement('Tyre supplier', -20_000, $race, $season);
        }
    }

    private function standing(int $race, int $pos, int $pts, int $season = self::SEASON): void
    {
        $managers = [];
        for ($i = 1; $i <= 28; $i++) {
            $managers[] = [
                'pos' => $i,
                'pts' => $i === $pos ? $pts : max(0, 70 - $i * 2),
                'manBgColor' => match (true) {
                    $i <= 3 => '#007700',
                    $i >= 26 => '#990000',
                    default => '#ffffff',
                },
            ];
        }
        $this->standings->save([
            'user_id' => self::USER, 'season' => $season, 'race' => $race,
            'own_pos' => $pos, 'own_pts' => $pts, 'group_label' => 'Amateur - 4',
            'managers_json' => json_encode($managers, JSON_THROW_ON_ERROR),
        ]);
    }

    private function movement(string $description, int $amount, int $race, int $season = self::SEASON): void
    {
        $at = sprintf('2026-10-%02d 12:00:00', $race);
        $this->ledger->save([
            'user_id' => self::USER, 'season' => $season, 'race' => $race, 'source' => 'economy',
            'occurred_at' => $at, 'description' => $description, 'amount' => $amount,
            'balance_after' => null, 'fingerprint' => sha1($description . $race . $amount),
        ]);
    }

    public function testTheDriverLineAndPanelAppearWithAMarket(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(),
            'driver_market' => ['updated_at' => null, 'rows' => [
                $this->marketRow(1),
                $this->marketRow(2, ['AGE' => 36]),
                $this->marketRow(3, ['OFF' => 1]),
            ]],
            'group_staff' => ['managers' => [['driSal' => '150000'], ['driSal' => '250000'], ['driSal' => '']]],
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        $panel = $card['driver'];
        self::assertNotNull($line);
        self::assertNotNull($panel);
        self::assertSame('Replace Old Hand with Driver 1', $line['answer']);
        self::assertSame($line['answer'], $panel['answer']);
        self::assertSame($line['figure'], $panel['figure']);
        self::assertSame($line['reason'], $panel['reason']);
        self::assertSame('replace', $panel['verdict']);
        self::assertCount(1, $panel['shortlist']);
        $pick = $panel['shortlist'][0];
        self::assertSame('Driver 1', $pick['name']);
        self::assertSame('100.0', $pick['rating']);
        self::assertSame('+14.0', $pick['gain']);
        self::assertSame(Money::short(100_000), $pick['salary']);
        self::assertSame(Money::short(1_000_000), $pick['to_sign']);
        self::assertSame([
            ['label' => 'Aged 35 or more', 'count' => 1],
            ['label' => 'Has offers', 'count' => 1],
        ], $panel['out']);
        self::assertSame(Money::short(200_000), $panel['group_average']);
        self::assertSame([
            'name' => 'Old Hand', 'rating' => '86.0', 'overall' => '90', 'cap' => 110, 'age' => 30,
            'salary' => Money::short(100_000), 'races_left' => 10,
        ], $panel['current']);
        self::assertSame([
            'Offer a 17-race contract. Each offer costs from $500,000 and is not refunded; drivers decide Mondays '
                . 'and Thursdays, 19:00–21:00 CET.',
        ], $panel['notes']);
    }

    public function testTheOfficeContractFiguresWinOverTheProfiles(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $panel = $service->forCockpit(self::USER, $this->cockpit([
            'office' => $this->office(['driId' => '42', 'driSalary' => '120000', 'driRacesLeft' => '7']),
            'driver_profile' => $this->driverProfile(['overall' => 90.5]),
            'driver_market' => null,
        ]))['driver'];

        self::assertNotNull($panel);
        self::assertNotNull($panel['current']);
        self::assertSame(Money::short(120_000), $panel['current']['salary']);
        self::assertSame(7, $panel['current']['races_left']);
        self::assertSame('90.5', $panel['current']['overall']);
    }

    public function testAMissingMarketKeepsTheContractVerdict(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(['racesLeft' => '3']),
            'driver_market' => null,
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        self::assertNotNull($line);
        self::assertStringStartsWith('Extend ', $line['answer']);
        self::assertNotNull($card['driver']);
        self::assertSame([], $card['driver']['shortlist']);
        self::assertContains('Group salaries unknown: salary line not applied', $card['driver']['notes']);
        self::assertContains('Driver market unavailable: nobody was compared', $card['driver']['notes']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function verdictsWithoutAShortlist(): array
    {
        return [
            'keep' => ['10', 'keep'],
            'extend' => ['3', 'extend'],
        ];
    }

    #[DataProvider('verdictsWithoutAShortlist')]
    public function testOnlyHireAndReplaceShowAShortlist(string $racesLeft, string $verdict): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        // Driver 1 scores what Old Hand does (86.0): no gain, but he passes every rule.
        $panel = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(['racesLeft' => $racesLeft]),
            'driver_market' => ['updated_at' => null, 'rows' => [
                $this->marketRow(1, ['CON' => 50, 'TAL' => 50, 'AGE' => 30]),
                $this->marketRow(2, ['AGE' => 36]),
            ]],
            'group_staff' => ['managers' => [['driSal' => '150000']]],
        ]))['driver'];

        self::assertNotNull($panel);
        self::assertSame($verdict, $panel['verdict']);
        self::assertSame([], $panel['shortlist']);
        self::assertSame([], $panel['out']);
        self::assertSame([], $panel['notes']);
    }

    public function testAnUnknownMarketIsNotedOnEveryVerdict(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $keep = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(),
            'driver_market' => null,
        ]))['driver'];
        $hire = $service->driverCard(99, [
            'office' => $this->office(['driId' => '0', 'cash' => 3_000_000]),
            'division' => 'Amateur',
            'driver_market' => null,
        ]);

        self::assertNotNull($keep);
        self::assertSame('keep', $keep['verdict']);
        self::assertSame('Driver market unavailable: nobody was compared', $keep['reason']);
        self::assertContains('Driver market unavailable: nobody was compared', $keep['notes']);
        self::assertNotNull($hire);
        self::assertContains('Driver market unavailable: nobody was compared', $hire['panel']['notes']);
    }

    /**
     * @return array<string, array{0: string, 1: ?int}>
     */
    public static function capsByDivision(): array
    {
        return [
            'a capped division' => ['Amateur', 110],
            'Elite has no cap' => ['Elite', null],
            'an unknown cap' => ['Pro', null],
        ];
    }

    #[DataProvider('capsByDivision')]
    public function testTheCurrentDriverCarriesTheCap(string $division, ?int $cap): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment(caps: ['Amateur' => 110, 'Elite' => 999]));

        $panel = $service->forCockpit(self::USER, $this->cockpit([
            'division' => $division,
            'driver_profile' => $this->driverProfile(),
            'driver_market' => null,
        ]))['driver'];

        self::assertNotNull($panel);
        self::assertNotNull($panel['current']);
        self::assertSame($cap, $panel['current']['cap']);
    }

    public function testTheCurrentDriversNameIsDecodedLikeTheMarkets(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(['driName' => 'Se&aacute;n O&#039;Neil']),
            'driver_market' => null,
        ]));

        self::assertSame("Seán O'Neil", $card['driver']['current']['name'] ?? null);
        self::assertSame("Keep Seán O'Neil", $card['driver']['answer'] ?? null);
    }

    public function testWithoutARecruitmentServiceThereIsNoDriverAdvice(): void
    {
        $this->seedPromotionFixture();

        $card = $this->service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(),
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]],
        ]));

        self::assertArrayHasKey('driver', $card);
        self::assertNull($card['driver']);
        self::assertNotContains('driver', array_column($card['lines'], 'key'));
    }

    public function testABrokenProfileHidesOnlyTheDriverLine(): void
    {
        $this->seedPromotionFixture();
        $cockpit = $this->cockpit(['driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]]]);
        $baseline = array_column($this->service->forCockpit(self::USER, $cockpit)['lines'], 'key');
        $service = $this->engineer(recruitment: $this->recruitment());

        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        $previous = ini_set('error_log', (string) $log);
        try {
            $card = $service->forCockpit(self::USER, ['driver_profile' => 'nonsense'] + $cockpit);
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $logged = (string) file_get_contents((string) $log);
        unlink((string) $log);

        self::assertNull($card['driver']);
        self::assertSame($baseline, array_column($card['lines'], 'key'));
        self::assertNotContains('driver', $baseline);
        self::assertStringContainsString('[Engineer] ', $logged);
    }

    public function testDriverCardShortlistsForAManagerWithNoDriver(): void
    {
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->driverCard(99, [
            'office' => $this->office(['driId' => '0', 'cash' => 3_000_000]),
            'division' => 'Amateur',
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1), $this->marketRow(2)]],
        ]);

        self::assertNotNull($card);
        self::assertStringStartsWith('Sign ', $card['line']['answer']);
        self::assertSame('driver', $card['line']['key']);
        self::assertSame('hire', $card['panel']['verdict']);
        self::assertNull($card['panel']['current']);
        self::assertCount(2, $card['panel']['shortlist']);
        self::assertNull($card['panel']['shortlist'][0]['gain']);
        self::assertSame('Finances unknown', $card['panel']['shortlist'][0]['fits']);
        self::assertContains('Finances unknown: only your cash balance was checked', $card['panel']['notes']);
    }

    public function testDriverCardHoldsOutADriverTheCashCannotSign(): void
    {
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->driverCard(99, [
            'office' => $this->office(['driId' => '', 'cash' => 600_000]),
            'division' => 'Amateur',
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1, ['FEE' => 200_000])]],
        ]);

        self::assertNotNull($card);
        self::assertSame('No driver passes your rules', $card['line']['answer']);
        self::assertSame([['label' => 'Switch cost over the plan', 'count' => 1]], $card['panel']['out']);
    }

    public function testDriverCardStandsWithoutTheArchiveTables(): void
    {
        $service = $this->engineer(recruitment: $this->recruitment());
        foreach (['user_standings', 'user_weekend_state', 'user_economy_ledger', 'user_season_objective'] as $table) {
            $this->db->exec('DROP TABLE ' . $table);
        }

        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        $previous = ini_set('error_log', (string) $log);
        try {
            $card = $service->driverCard(99, [
                'office' => $this->office(['driId' => '0', 'cash' => 600_000]),
                'division' => 'Amateur',
                'driver_market' => ['updated_at' => null, 'rows' => [
                    $this->marketRow(1, ['FEE' => 200_000]),
                    $this->marketRow(2),
                ]],
            ]);
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $logged = (string) file_get_contents((string) $log);
        unlink((string) $log);

        self::assertStringContainsString('[Engineer] PDOException', $logged);
        self::assertNotNull($card);
        self::assertSame('Sign Driver 2', $card['line']['answer']);
        self::assertSame([['label' => 'Switch cost over the plan', 'count' => 1]], $card['panel']['out']);
    }

    public function testDriverCardIsNullOnceTheSeasonIsOver(): void
    {
        $this->seedPromotionFixture();
        $this->standing(17, 2, 120);
        $service = $this->engineer(recruitment: $this->recruitment());

        self::assertNull($service->driverCard(self::USER, [
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 18, 'driId' => '0', 'cash' => 3_000_000],
            'division' => 'Amateur',
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]],
        ]));
    }

    public function testSeasonOverGivesNoDriverLineOrPanel(): void
    {
        $this->seedPromotionFixture();
        $this->standing(17, 2, 120);
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => 18],
            'driver_profile' => $this->driverProfile(),
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]],
        ]));

        self::assertTrue($card['objective']['over']);
        self::assertNull($card['driver']);
        self::assertNotContains('driver', array_column($card['lines'], 'key'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function missingContractFigures(): array
    {
        return [
            'no races left' => [['racesLeft' => null]],
            'no salary' => [['salary' => null]],
            'no overall' => [['overall' => '-']],
        ];
    }

    /** @param array<string, mixed> $profile */
    #[DataProvider('missingContractFigures')]
    public function testAContractFigureMissingFromOfficeAndProfileHidesOnlyTheDriverLine(array $profile): void
    {
        $this->seedPromotionFixture();
        $cockpit = $this->cockpit(['driver_market' => null]);
        $baseline = array_column($this->service->forCockpit(self::USER, $cockpit)['lines'], 'key');
        $service = $this->engineer(recruitment: $this->recruitment());

        $log = tempnam(sys_get_temp_dir(), 'engineer-log');
        $previous = ini_set('error_log', (string) $log);
        try {
            $card = $service->forCockpit(
                self::USER,
                ['driver_profile' => $this->driverProfile($profile)] + $cockpit,
            );
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $logged = (string) file_get_contents((string) $log);
        unlink((string) $log);

        self::assertNull($card['driver']);
        self::assertSame($baseline, array_column($card['lines'], 'key'));
        self::assertStringContainsString('[Engineer] UnexpectedValueException', $logged);
    }

    public function testNoRacesLeftIsAFigureNotAGap(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(['racesLeft' => 0]),
            'driver_market' => null,
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        self::assertNotNull($line);
        self::assertStringStartsWith('Extend ', $line['answer']);
        self::assertSame(0, $card['driver']['current']['races_left'] ?? null);
    }

    public function testAFractionAboveTheCapIsOverTheCap(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(['overall' => 110.4]),
            'driver_market' => null,
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        self::assertNotNull($line);
        self::assertSame('Keep Old Hand', $line['answer']);
        self::assertStringStartsWith('Over the 110 cap', $line['reason']);
        self::assertSame('110.4', $card['driver']['current']['overall'] ?? null);
    }

    public function testOnlyTheRacesFromTheNextOneOnCountTowardsTheFavourites(): void
    {
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->driverCard(99, [
            'office' => $this->office(['driId' => '0', 'cash' => 3_000_000]),
            'division' => 'Amateur',
            'season_calendar' => [
                ['race' => 9, 'track_name' => 'Testring', 'track_id' => 5],
                ['race' => 10, 'track_name' => 'Testring', 'track_id' => 6],
                ['race' => 11, 'track_name' => 'Testring', 'track_id' => 7],
            ],
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1, ['FAV' => [5, 6, 7]])]],
        ]);

        self::assertNotNull($card);
        self::assertSame(2, $card['panel']['shortlist'][0]['favourites']);
    }

    /**
     * A retiring driver with 10 races on his contract leaves with the season: within EXTEND_AT (5) races of
     * its end he is replaced, before that he is kept.
     *
     * @return array<string, array{0: int, 1: bool, 2: string}>
     */
    public static function seasonRacesLeft(): array
    {
        return [
            'calendar, 5 from race 13 on' => [13, true, 'Driver market unavailable'],
            'calendar, 6 from race 12 on' => [12, true, 'Keep Old Hand'],
            'no calendar, 17 - 13 + 1 = 5' => [13, false, 'Driver market unavailable'],
            'no calendar, 17 - 12 + 1 = 6' => [12, false, 'Keep Old Hand'],
        ];
    }

    #[DataProvider('seasonRacesLeft')]
    public function testARetiringDriverIsReplacedOnlyNearTheSeasonsEnd(int $raceNb, bool $calendar, string $answer): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());
        $rows = array_map(
            static fn (int $race): array => ['race' => $race, 'track_name' => 'Testring'],
            range(1, SeasonObjective::RACES),
        );

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'office' => ['seasonNb' => self::SEASON, 'raceNb' => $raceNb],
            'season_calendar' => $calendar ? $rows : [],
            'driver_profile' => $this->driverProfile(['retiring' => 1]),
            'driver_market' => null,
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        self::assertNotNull($line);
        self::assertSame($answer, $line['answer']);
        if ($answer === 'Keep Old Hand') {
            self::assertSame('Retires at the end of the season', $line['reason']);
        }
    }

    public function testAnExtensionGproRefusesKeepsTheDriver(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(['racesLeft' => '3', 'errorMsgExtend' => 'Not now']),
            'driver_market' => null,
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        self::assertNotNull($line);
        self::assertSame('Keep Old Hand', $line['answer']);
        self::assertSame('GPRO offers no extension now', $line['reason']);
        self::assertNull($card['driver']['extension'] ?? null);
    }

    public function testADivisionWithNoBaselineStillAdvisesUnranked(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment(baseline: false));

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(),
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]],
        ]));

        $line = array_column($card['lines'], null, 'key')['driver'] ?? null;
        self::assertNotNull($line);
        self::assertSame('Keep Old Hand', $line['answer']);
        self::assertSame('No division baseline: drivers not ranked', $line['reason']);
        self::assertNotNull($card['driver']);
        self::assertNotNull($card['driver']['current']);
        self::assertNull($card['driver']['current']['rating']);
        self::assertSame([], $card['driver']['shortlist']);
    }

    /** A driver may take what is spare plus this weekend's upgrades, which can wait. */
    public function testADriverMaySpendWhatIsSpareAndTheUpgradesMoney(): void
    {
        $this->seedPromotionFixture();
        $this->seedWearTracks();
        $service = $this->engineer(recruitment: $this->recruitment());
        $fits = fn (int $fee): string => $service->forCockpit(self::USER, $this->upgradeCockpit(30) + [
            'driver_profile' => $this->driverProfile(),
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1, ['FEE' => $fee])]],
        ])['driver']['shortlist'][0]['fits'] ?? 'none';

        self::assertSame('In the plan', $fits(100_000));
        $plan = $this->savedPlan();
        self::assertNotSame('In the plan', $fits($plan['envelope'] + $plan['upgrades'] + 1));
    }

    public function testDriverCardIsNullWithoutARecruitmentService(): void
    {
        self::assertNull($this->service->driverCard(99, [
            'office' => $this->office(['driId' => '0']),
            'division' => 'Amateur',
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]],
        ]));
    }

    public function testTheStaleBranchCarriesNoDriverPanel(): void
    {
        $this->seedPromotionFixture();
        $service = $this->engineer(recruitment: $this->recruitment());

        $card = $service->forCockpit(self::USER, $this->cockpit([
            'driver_profile' => $this->driverProfile(),
            'driver_market' => ['updated_at' => null, 'rows' => [$this->marketRow(1)]],
        ]), stale: true);

        self::assertArrayHasKey('driver', $card);
        self::assertNull($card['driver']);
    }

    /**
     * @param bool $baseline false: the division has no ideal driver to rate against
     * @param array<string, int> $caps
     */
    private function recruitment(bool $baseline = true, array $caps = ['Amateur' => 110]): RecruitmentService
    {
        $ideal = new class ($baseline) extends IdealPilotService {
            public function __construct(private readonly bool $baseline)
            {
            }

            public function getIdealPilot(string $division): array
            {
                if (!$this->baseline) {
                    return ['count' => 0, 'stats' => []];
                }

                return ['count' => 5, 'stats' => [
                    'Concentration' => 100, 'Talent' => 100, 'Aggressiveness' => 50, 'Experience' => 50,
                    'Technical Insight' => 50, 'Stamina' => 50, 'Charisma' => 50, 'Motivation' => 50,
                    'Weight (Kg)' => 90, 'Age' => 28,
                ]];
            }
        };

        return new RecruitmentService(
            [
                'CON' => 'Concentration', 'TAL' => 'Talent', 'AGG' => 'Aggressiveness', 'EXP' => 'Experience',
                'TEI' => 'Technical Insight', 'STA' => 'Stamina', 'CHA' => 'Charisma', 'MOT' => 'Motivation',
                'WEI' => 'Weight', 'AGE' => 'Age',
            ],
            $caps,
            $ideal,
        );
    }

    /**
     * A market driver who matches the ideal exactly (rating 100), cheap and free to sign.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function marketRow(int $id, array $overrides = []): array
    {
        return $overrides + [
            'ID' => $id, 'NAME' => 'Driver ' . $id, 'OA' => 100, 'AGE' => 28, 'SAL' => 100_000, 'FEE' => 0,
            'OFF' => 0, 'RET' => 0, 'FAV' => [],
            'CON' => 100, 'TAL' => 100, 'AGG' => 50, 'EXP' => 50, 'TEI' => 50, 'STA' => 50, 'CHA' => 50,
            'MOT' => 50, 'WEI' => 90,
        ];
    }

    /**
     * A GPRO driver profile rated 86.0 against the ideal: 50 short on two skills, two years older.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function driverProfile(array $overrides = []): array
    {
        return $overrides + [
            'driName' => 'Old Hand', 'overall' => 90, 'age' => 30, 'retiring' => 0, 'salary' => '100000',
            'racesLeft' => '10', 'seventeenRaceRenewFee' => 200_000, 'seventeenRaceRenewSalary' => 110_000,
            'errorMsgExtend' => '',
            'concentration' => 50, 'talent' => 50, 'aggressiveness' => 50, 'experience' => 50,
            'techInsight' => 50, 'stamina' => 50, 'charisma' => 50, 'motivation' => 50, 'weight' => 90,
        ];
    }
}
