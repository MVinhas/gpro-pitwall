<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use App\Support\Env;

Env::load(__DIR__ . '/.env');

// Timestamps are stored and rendered as UTC (SQLite datetime('now')). Pin
// PHP's default timezone to UTC so those naive strings stay unambiguous on any
// host. Per-visitor localisation happens client-side (see assets/js/localtime).
date_default_timezone_set('UTC');

$container = [];
$container['settings'] = [
    'is_dev' => Env::bool('IS_DEV'),
    'db_file' => Env::get('DB_FILE', 'gpro_pilots.sqlite'),
];

$container['config'] = [
    'app' => require __DIR__ . '/config/game_constants.php',
    'secrets' => file_exists(__DIR__ . '/config/secrets.php') ? require __DIR__ . '/config/secrets.php' : [],
];

$container['config']['settings'] = $container['settings'];

$container['version'] = \App\Support\Version::current();

$container['config']['api'] = [
    'base_url'        => Env::get('GPRO_API_BASE_URL', 'https://gpro.net'),
    'version'         => $container['version'],
    'connect_timeout' => Env::int('GPRO_API_CONNECT_TIMEOUT', 10),
    'timeout'         => Env::int('GPRO_API_TIMEOUT', 30),
    'market_timeout'  => Env::int('GPRO_API_MARKET_TIMEOUT', 60),
];

use App\Database\Database;
use App\Database\DatabaseSeeder;
use App\Security\ApiTokenCrypto;

$container['db'] = Database::getConnection();

$container['service.api_token_crypto'] = new ApiTokenCrypto(Env::required('APP_SECRET'));

$container['db.seeder'] = new DatabaseSeeder(
    $container['db'],
    $container['config']['app']['stats_schema'],
    $container['config']['app']['divisions'],
    $container['config']['secrets'],
    $container['service.api_token_crypto'],
);
$container['db.seeder']->migrate();

use App\Cache\CacheFactory;

$cacheConfig = [
    'CACHE_DRIVER'   => Env::get('CACHE_DRIVER', 'filesystem'),
    'REDIS_HOST'     => Env::get('REDIS_HOST', '127.0.0.1'),
    'REDIS_PORT'     => Env::int('REDIS_PORT', 6379),
    'REDIS_PASSWORD' => Env::get('REDIS_PASSWORD'),
    // Cache keys are namespaced by app version so a release never reads a
    // previous release's payload shape out of a segment it cannot wipe (APCu,
    // Redis). Override to force an early rotation without a version bump.
    'CACHE_NAMESPACE' => Env::get('CACHE_NAMESPACE', $container['version']),
];

$container['service.cache'] = CacheFactory::create($cacheConfig);

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
$loader = new FilesystemLoader(__DIR__ . '/templates');
$container['twig'] = new Environment($loader, [
    'debug' => $container['settings']['is_dev'],
]);
if ($container['settings']['is_dev']) {
    $container['twig']->addExtension(new \Twig\Extension\DebugExtension());
}
$container['twig']->addGlobal('app_version', $container['version']);
// Canonical origin for SEO tags (rel=canonical, og:url, og:image). Override
// with APP_PUBLIC_URL when serving from a different domain (e.g. staging).
$container['twig']->addGlobal(
    'canonical_host',
    rtrim(Env::get('APP_PUBLIC_URL', 'https://gpro-pitwall.com'), '/'),
);
$container['twig']->addGlobal('no_pilot_message', \App\Controller\StrategyController::NO_PILOT_MESSAGE);
$container['twig']->addGlobal('generic_error_message', \App\Controller\StrategyController::GENERIC_ERROR_MESSAGE);
$container['twig']->addGlobal('no_data_message', \App\Controller\StrategyController::NO_DATA_MESSAGE);

use App\Repository\PilotRepository;
use App\Repository\DivisionMetadataRepository;
use App\Repository\TrackRepository;

$container['repo.pilot'] = new PilotRepository($container['db']);
$container['repo.metadata'] = new DivisionMetadataRepository($container['db']);
$container['repo.track'] = new TrackRepository($container['db']);
$container['repo.audit'] = new \App\Repository\AuditLogRepository($container['db']);

use App\Service\PilotCalculatorService;
use App\Service\IdealPilotService;
use App\Service\InsightService;
use App\Service\RecruitmentService;
use App\Service\CarWearService;
use App\Service\FuelModel;
use App\Service\StrategyService;
use App\Service\GproApiClient;
use App\Service\GproDataMapper;
use App\Service\SetupCalculatorService;
use App\Service\TrainingService;
use App\Service\GproSyncService;
use App\Security\EmailCrypto;

$container['service.email_crypto'] = new EmailCrypto(Env::required('APP_SECRET'));

$container['service.user_repo'] = new \App\Repository\UserRepository(
    $container['db'],
    $container['service.email_crypto'],
    $container['service.api_token_crypto'],
);
$container['service.token_repo'] = new \App\Repository\TokenRepository($container['db']);
$container['service.pending_registration_repo'] = new \App\Repository\PendingRegistrationRepository(
    $container['db'],
    $container['service.email_crypto'],
);
$container['service.security_log'] = new \App\Service\SecurityLogger();

$container['service.persistent_token_repo'] =
    new \App\Repository\PersistentTokenRepository($container['db']);

// Secure cookie flag: true whenever the request is HTTPS, and always in prod
// (so a misconfigured proxy can never downgrade a long-lived remember cookie).
$cookiesSecure = \App\Support\RequestContext::isHttps($_SERVER)
    || !$container['settings']['is_dev'];
$container['service.persistent_login'] = new \App\Service\PersistentLoginService(
    $container['service.persistent_token_repo'],
    new \App\Service\PhpCookieJar(),
    $cookiesSecure,
    60 * 60 * 24 * 30,
    $container['service.security_log'],
);

$container['service.authorize'] = new \App\Security\Authorize($container['service.user_repo']);

// "Keep me signed in": with no active session but a valid remember cookie,
// silently re-establish the session before identity is resolved below.
// Restored sessions are marked not-fresh so the step-up gate re-prompts before
// sensitive actions.
if (empty($_SESSION['user_id'])) {
    $restoredUserId = $container['service.persistent_login']->restore();
    if ($restoredUserId !== null) {
        $restoredUser = $container['service.user_repo']->findById($restoredUserId);
        if ($restoredUser !== null) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['user_id']    = $restoredUserId;
            $_SESSION['username']   = $restoredUser['username'];
            $_SESSION['auth_fresh'] = false;
        }
    }
}

// Logged-in identity as Twig globals so layout-level features (e.g. the
// Simple Analytics gate injected at build time) work on EVERY page, not just
// the controllers that happen to pass `is_logged_in`/`user` in their render.
$currentUserId = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$currentUser   = $currentUserId
    ? $container['service.user_repo']->findById($currentUserId)
    : null;
if ($currentUserId && !$currentUser) {
    session_destroy();
    $currentUserId = 0;
}
// Redact the decrypted API token before exposing the user as a Twig global:
// no template needs it, and keeping it out of the global means a future
// {{ user.api_token }} can't accidentally leak the secret into HTML.
$currentUserSafe = $currentUser;
if (is_array($currentUserSafe)) {
    unset($currentUserSafe['api_token']);
}
$container['twig']->addGlobal('is_logged_in', $currentUser !== null);
$container['twig']->addGlobal('user', $currentUserSafe);
// A separate global rather than a key on `user`: controllers that pass their own
// `user` into render would otherwise shadow it (the Account page does).
// A first sync that is owed but not yet run (see AuthService::SYNC_PENDING)
// reads as running: the skeleton page is about to run it.
$container['twig']->addGlobal(
    'sync_state',
    $currentUser !== null
        ? (!empty($_SESSION[\App\Service\AuthService::SYNC_PENDING]) && !empty($currentUser['api_token'])
            ? \App\Support\SyncState::RUNNING
            : \App\Support\SyncState::forUser($currentUser))
        : null,
);
// True when a race has finished since the last sync, so the status line can ask
// for a re-sync before the manager plans on last race's data.
$raceDays = \App\Support\RaceWindow::parseDays(Env::get('GPRO_RACE_DAYS', '2,5'));
$lastSyncedAt = $currentUser['last_synced_at'] ?? null;
$container['sync_stale'] = \App\Support\SyncState::isStale(
    is_string($lastSyncedAt) ? $lastSyncedAt : null,
    new DateTimeImmutable('now'),
    $raceDays,
);
$container['twig']->addGlobal('sync_stale', $container['sync_stale']);

$mailCfg = [
    'host'       => Env::get('MAIL_HOST', 'localhost'),
    'port'       => Env::get('MAIL_PORT', '25'),
    'user'       => Env::get('MAIL_USER', ''),
    'pass'       => Env::get('MAIL_PASS', ''),
    'from'       => Env::get('MAIL_FROM', 'admin@gpro-pitwall.com'),
    'from_name'  => Env::get('MAIL_FROM_NAME', 'GPRO Pitwall'),
    'encryption' => Env::get('MAIL_ENCRYPTION', 'tls'),
    'is_dev'     => $container['settings']['is_dev'],
    'mail_dir'   => __DIR__ . '/var/mail',
];

$container['service.rate_limiter'] = new \App\Service\RateLimiterService($container['service.cache']);
$container['service.email_service']  = new \App\Service\EmailService($mailCfg);
$container['service.recaptcha'] = new \App\Service\ReCaptchaService(
    Env::get('RECAPTCHA_SECRET_KEY', ''),
    $container['settings']['is_dev'],
);

// Server-wide outbound throttle: all GPRO calls leave from one host IP, so cap
// the aggregate rate (token bucket shared across workers via an flock'd file in
// var/cache) regardless of how many users sync at once. Disable with GPRO_API_RATE=0.
$container['service.api_throttle'] = new \App\Service\GproApiThrottle(
    __DIR__ . '/var/cache/gpro_api_throttle.json',
    Env::float('GPRO_API_RATE', 2.0),
    Env::float('GPRO_API_BURST', 4.0),
    Env::int('GPRO_API_MAX_BLOCK_MS', 4000),
);
$container['service.api_fetcher'] = new \App\Service\GproApiFetcher(
    $container['config']['api'],
    $container['service.api_throttle'],
);
$container['archive.sanitizer'] = new \App\Archive\ArchiveSanitizer();
$container['repo.api_archive'] = new \App\Repository\ApiArchiveRepository(
    $container['db'],
    $container['archive.sanitizer'],
);
$container['service.api_client'] = new GproApiClient(
    $container['service.api_fetcher'],
    $container['service.cache'],
    $container['repo.api_archive'],
);

// The header strip under the page title (Re-sync button; cash, division, next
// race) belongs to the layout, so every signed-in page gets it — not only the
// screens whose controller happened to assemble it.
//
// A Twig function rather than a global so it is computed only when a page
// actually renders the strip: JSON endpoints and redirects run this bootstrap
// too and must not pay for three cache reads they never show. Memoised, so the
// layout can call it more than once in a render for free.
$container['service.billboard'] = new \App\Service\BillboardService(
    $container['service.api_client'],
    $container['config']['app']['divisions'],
);
$billboardMemo = ['done' => false, 'value' => null];
$container['twig']->addFunction(new \Twig\TwigFunction(
    'billboard',
    static function () use ($container, $currentUser, &$billboardMemo): ?array {
        if (!$billboardMemo['done']) {
            $token = is_array($currentUser) ? (string) ($currentUser['api_token'] ?? '') : '';
            $billboardMemo['value'] = $token === ''
                ? null
                : $container['service.billboard']->forToken($token);
            $billboardMemo['done'] = true;
        }

        return $billboardMemo['value'];
    },
));

// A new GPRO track's row is a best guess until its races tune it: every screen that reads one says so at the top.
$container['twig']->addGlobal('estimated_tracks', $container['repo.track']->estimatedNames());

// can_submit is "signed in" by definition (see Access tiers). Only one
// controller ever passed it, which is why the Re-sync button vanished from
// every other page. As a global it holds everywhere; a controller that passes
// it explicitly still wins for its own render.
$container['twig']->addGlobal('can_submit', $currentUser !== null);

// Same story for the API-budget pill in the header: it is session data, but it
// only appeared on pages whose controller copied it into the render. Contact
// and the control panel never did. A controller that passes a value set later
// in the request still overrides these for its own render.
$container['twig']->addGlobal('api_limit', $_SESSION['api_limit'] ?? '?');
$container['twig']->addGlobal('api_limit_updated_at', $_SESSION['api_limit_updated_at'] ?? null);
$container['repo.race_telemetry'] = new \App\Repository\RaceTelemetryRepository($container['db']);
$container['repo.standings'] = new \App\Repository\StandingsRepository($container['db']);
$container['repo.weekend_state'] = new \App\Repository\WeekendStateRepository($container['db']);
$container['repo.economy_ledger'] = new \App\Repository\EconomyLedgerRepository($container['db']);
$telemetryMapper = new \App\Telemetry\RaceTelemetryMapper();
$container['service.race_telemetry'] = new \App\Service\RaceTelemetryService(
    $container['repo.race_telemetry'],
    $telemetryMapper,
);
$container['service.race_intelligence'] = new \App\Service\RaceIntelligenceService(
    $container['repo.race_telemetry'],
);
$container['repo.race_history'] = new \App\Repository\RaceHistoryRepository($container['db']);
$container['service.ctr_model'] = new \App\Service\CtrModelService(
    $container['repo.race_telemetry'],
    $container['repo.race_history'],
    $container['service.cache'],
);
$container['service.race_history'] = new \App\Service\RaceHistoryService(
    $container['repo.race_history'],
    new \App\Telemetry\RaceHistoryMapper(),
    $container['repo.track'],
);
$container['repo.projection_state'] = new \App\Repository\ProjectionStateRepository($container['db']);
$container['archive.snapshots'] = new \App\Archive\RaceSnapshotReader($container['repo.api_archive']);
$container['archive.analyses'] = new \App\Archive\AnalysisReader($container['repo.api_archive']);
$container['archive.projector'] = new \App\Archive\ArchiveProjector(
    $container['db'],
    $container['repo.projection_state'],
    new \App\Archive\WeekendStateProjector(
        $container['repo.api_archive'],
        $container['repo.weekend_state'],
        $container['archive.snapshots'],
    ),
    new \App\Archive\StandingsProjector(
        $container['repo.api_archive'],
        $container['repo.standings'],
        $container['archive.snapshots'],
    ),
    new \App\Archive\LedgerProjector(
        $container['repo.api_archive'],
        $container['repo.economy_ledger'],
        $container['archive.analyses'],
    ),
    $container['service.race_history'],
    $container['archive.snapshots'],
    $container['archive.analyses'],
);
$container['service.debrief'] = new \App\Service\DebriefService(
    $container['repo.race_history'],
    $container['repo.race_telemetry'],
    $container['service.race_intelligence'],
);
$container['service.calculator'] = new PilotCalculatorService(
    $container['config']['secrets']['pilot_factors'],
    $container['config']['secrets']['division_caps']
);

$container['service.baseline_autofill'] = new \App\Service\BaselineAutoFillService(
    $container['repo.race_telemetry'],
    $container['repo.pilot'],
    $container['service.calculator'],
);
$container['sync.contexts'] = new \App\Sync\SyncContextFactory(
    $container['service.api_client'],
    $container['repo.api_archive'],
);
$container['sync.fetcher'] = new \App\Sync\EndpointFetcher($container['service.api_client']);
// RaceAnalysis is phase-2 work for every user: the idle harvest fetches it, the
// page-critical sync no longer does. One planner so both agree on that.
$container['sync.planner'] = new \App\Sync\SyncPlanner();
$container['service.gpro_sync'] = new GproSyncService(
    $container['service.api_client'],
    $container['service.user_repo'],
    $container['service.cache'],
    $container['sync.contexts'],
    $container['sync.fetcher'],
    $container['sync.planner'],
    Env::int('SYNC_SAFETY_MARGIN', 20),
);
$container['service.risk_curve'] = new \App\Service\RiskCurveService(
    $container['repo.race_telemetry'],
    $container['service.cache'],
);
$container['service.race_replay'] = new \App\Service\RaceReplayService(
    $container['repo.race_history'],
    $container['repo.race_telemetry'],
    $telemetryMapper,
    new \App\Telemetry\RaceReplayMapper(),
    $container['archive.analyses'],
);
$container['service.harvest'] = new \App\Service\HarvestService(
    $container['service.api_client'],
    $container['service.cache'],
    $container['repo.api_archive'],
    $container['sync.contexts'],
    $container['sync.fetcher'],
    $container['sync.planner'],
    $container['service.api_throttle'],
    $container['archive.projector'],
    $container['archive.snapshots'],
    $container['service.race_telemetry'],
    $container['service.baseline_autofill'],
    $container['repo.race_history'],
    $container['service.race_replay'],
);
$container['service.auth_service']  = new \App\Service\AuthService(
    $container['service.user_repo'],
    $container['service.token_repo'],
    $container['service.pending_registration_repo'],
    $container['service.email_service'],
    $container['service.rate_limiter'],
    $container['service.recaptcha'],
    $container['service.email_crypto'],
    Env::required('APP_SECRET'),
    $container['service.persistent_login'],
    $container['service.security_log'],
    Env::int('VERIFICATION_CODE_TTL_SECONDS', 600),
    Env::int('VERIFICATION_MAX_ATTEMPTS', 5),
    Env::int('MAX_CODES_PER_USER_PER_HOUR', 3),
    new \App\Support\ResponseFloor(Env::float('REGISTRATION_MIN_SECONDS', 2.0)),
);
$container['service.data_mapper'] = new GproDataMapper();

$container['service.ideal_pilot'] = new IdealPilotService(
    $container['repo.pilot'],
    $container['service.calculator'],
    $container['config']['app']['stats_schema']
);

$container['service.insight'] = new InsightService($container['config']['app']['divisions']);

$container['service.recruitment'] = new RecruitmentService(
    $container['config']['app']['csv_to_schema_map'],
    $container['config']['secrets']['division_caps'],
    $container['service.ideal_pilot']
);

$container['service.car_wear'] = new CarWearService(
    $container['db'],
    $container['config']['secrets']
);

$container['service.fuel_model'] = new FuelModel($container['config']['secrets']);

$container['service.strategy'] = new StrategyService(
    $container['db'],
    $container['config']['secrets'],
    $container['service.fuel_model']
);
$container['service.setup_calculator'] = new SetupCalculatorService($container['db'], $container['config']['secrets']);
$container['service.training'] = new TrainingService($container['db']);

use App\Controller\PageController;
use App\Controller\BaselineController;
use App\Controller\RecruitmentController;
use App\Controller\TrainingController;
use App\Controller\StrategyController;
use App\Controller\AuthController;

$container['service.race_weather'] = new \App\Service\RaceWeatherService();
$container['service.early_quali_bonus'] = new \App\Service\EarlyQualifyingBonusService($raceDays);
$container['service.risk_advisor'] = new \App\Service\RiskAdvisorService();
$container['service.pha_match'] = new \App\Service\PhaMatchService();

$container['controller.strategy'] = new StrategyController(
    $container['service.strategy'],
    $container['service.api_client'],
    $container['service.data_mapper'],
    $container['service.setup_calculator'],
    $container['service.authorize'],
    $container['service.race_weather'],
    $container['service.risk_advisor'],
    $container['service.pha_match'],
    $container['service.car_wear'],
    $container['twig'],
);

$container['controller.auth'] = new AuthController(
    $container['service.auth_service'],
    $container['twig'],
    Env::get('RECAPTCHA_SITE_KEY', '')
);

$container['service.boost_fuel'] = new \App\Service\BoostFuelService();
$container['service.wear_advisor'] = new \App\Service\WearAdvisorService();
$container['service.upgrade_advisor'] = new \App\Service\PartUpgradeAdvisorService(
    $container['service.pha_match'],
    $container['config']['secrets']['part_pha_contribution'] ?? [],
);
$seasonBudget = new \App\Engineer\SeasonBudget($container['service.car_wear']);
$container['service.swap_level_picker'] = new \App\Engineer\SwapLevelPicker(
    $seasonBudget,
    $container['config']['secrets']['part_pha_contribution'] ?? [],
);

$container['service.swap_advisor'] = new \App\Service\PartSwapAdvisorService(
    $container['service.car_wear'],
    $container['service.pha_match'],
    $container['service.upgrade_advisor'],
    $container['service.swap_level_picker'],
);
$container['service.training_advisor'] = new \App\Service\TrainingAdvisorService(
    $container['config']['secrets']['pilot_recruitment_factors'] ?? [],
);
$container['service.testing_projection'] = new \App\Service\TestingProjectionService(
    $container['config']['secrets']['testing_priority_points'] ?? [],
    (float) ($container['config']['secrets']['testing_decay_factor'] ?? 0.5),
);
$container['service.sponsor_advisor'] = new \App\Service\SponsorAdvisorService();
$container['service.testing_targets'] = new \App\Service\TestingTargetsService();
$container['service.season_calendar'] = new \App\Service\SeasonCalendarService();
$container['service.training_wear_projection'] = new \App\Service\TrainingWearProjectionService(
    $container['service.car_wear'],
    $container['service.wear_advisor'],
);

$container['controller.testing'] = new \App\Controller\TestingController(
    $container['service.api_client'],
    $container['service.data_mapper'],
    $container['service.setup_calculator'],
    $container['service.car_wear'],
    $container['config']['secrets']['testing_priority_points'] ?? [],
);

$container['service.car_wear_planner'] = new \App\Service\CarWearPlannerService(
    $container['service.car_wear'],
);
$container['controller.car_wear'] = new \App\Controller\CarWearController(
    $container['service.api_client'],
    $container['service.data_mapper'],
    $container['service.car_wear'],
    $container['service.car_wear_planner'],
    $container['service.season_calendar'],
);

$container['repository.season_objective'] = new \App\Repository\SeasonObjectiveRepository($container['db']);
$container['repository.weekend_choice'] = new \App\Repository\WeekendChoiceRepository($container['db']);
$container['repository.season_budget'] = new \App\Repository\SeasonBudgetRepository($container['db']);

$ctrCeiling = new \App\Engineer\CtrCeiling($container['service.car_wear']);

$container['service.race_engineer'] = new \App\Service\RaceEngineerService(
    $container['repository.season_objective'],
    $container['repo.standings'],
    $container['repo.weekend_state'],
    $container['repo.economy_ledger'],
    $container['repo.track'],
    $container['service.car_wear'],
    $container['service.car_wear_planner'],
    new \App\Engineer\CtrPlanner($ctrCeiling, $seasonBudget),
    $container['repository.season_budget'],
    $ctrCeiling,
    $container['service.risk_advisor'],
    $container['service.boost_fuel'],
    new \App\Engineer\BoostPlanner($container['service.car_wear'], $seasonBudget),
    $container['service.fuel_model'],
    new \App\Engineer\UpgradeRanker(
        $seasonBudget,
        $container['config']['secrets']['part_pha_contribution'] ?? [],
    ),
    $container['service.swap_advisor'],
    $container['repo.race_telemetry'],
    $container['service.ideal_pilot'],
    $container['service.ctr_model'],
    (float) ($container['config']['secrets']['tyre_calc']['clear_track_risk_gain_lap_fraction'] ?? 0.0),
    $container['repository.weekend_choice'],
    recruitment: $container['service.recruitment'],
    riskCurves: $container['service.risk_curve'],
);

$container['controller.page'] = new PageController(
    $container['service.ideal_pilot'],
    $container['service.insight'],
    $container['repo.metadata'],
    $container['service.training'],
    $container['service.user_repo'],
    $container['service.api_client'],
    $container['service.pha_match'],
    $container['service.race_weather'],
    $container['service.early_quali_bonus'],
    $container['service.car_wear'],
    $container['service.wear_advisor'],
    $container['service.swap_advisor'],
    $container['service.testing_projection'],
    $container['service.sponsor_advisor'],
    $container['service.testing_targets'],
    $container['service.season_calendar'],
    $container['service.training_advisor'],
    $container['service.training_wear_projection'],
    $container['controller.strategy'],
    $container['controller.testing'],
    $container['controller.car_wear'],
    $container['service.data_mapper'],
    $container['service.recruitment'],
    $container['service.gpro_sync'],
    $container['service.harvest'],
    $container['service.race_engineer'],
    $container['sync_stale'],
    $container['twig'],
    $container['config']
);

$container['service.php_floor'] = new \App\Support\PhpSecurityFloor(
    Env::get('PHP_SECURITY_FLOOR', \App\Support\PhpSecurityFloor::DEFAULT),
);

$container['controller.debug'] = new \App\Controller\DebugController(
    $container['service.user_repo'],
    $container['service.cache'],
    $container['twig'],
    Database::path(),
    $container['service.authorize'],
    $container['service.php_floor'],
);

$container['controller.baseline'] = new BaselineController(
    $container['repo.pilot'],
    $container['repo.metadata'],
    $container['service.calculator'],
    $container['config']['app']['stats_schema'],
    $container['service.authorize'],
);

$container['service.contact'] = new \App\Service\ContactService(
    $container['service.email_service'],
    $container['service.rate_limiter'],
    $container['service.user_repo'],
    $container['service.email_crypto'],
    $container['service.security_log'],
);

$container['controller.contact'] = new \App\Controller\ContactController(
    $container['service.contact'],
    $container['service.authorize'],
    $container['twig'],
);

$container['controller.control_panel'] = new \App\Controller\ControlPanelController(
    $container['service.user_repo'],
    $container['twig'],
    $container['service.authorize'],
    $container['service.auth_service'],
    new \App\Service\AccountErasureService($container['service.user_repo'], $container['service.cache']),
);

$container['controller.recruitment'] = new RecruitmentController(
    $container['service.api_client'],
    $container['service.authorize'],
);

$container['controller.training'] = new TrainingController(
    $container['service.training'],
    $container['service.calculator'],
    $container['service.authorize'],
);

use App\Controller\ApiWarmupController;

$container['controller.api_warmup'] = new ApiWarmupController(
    $container['service.gpro_sync'],
    $container['service.authorize'],
);

$container['controller.api_harvest'] = new \App\Controller\ApiHarvestController(
    $container['service.harvest'],
    $container['service.authorize'],
);

$container['controller.health'] = new \App\Controller\HealthController(
    $container['db'],
    $container['service.cache'],
    $container['service.authorize'],
    $container['settings']['is_dev'],
    $container['service.php_floor'],
);

$container['service.admin_users'] = new \App\Service\AdminUserService(
    $container['service.user_repo'],
    $container['repo.audit'],
    $container['service.auth_service'],
    $container['service.pending_registration_repo'],
);

$container['controller.admin_users'] = new \App\Controller\AdminUserController(
    $container['service.admin_users'],
    $container['service.authorize'],
    $container['twig'],
);

$wearCalibration = new \App\Calibration\WearCalibration($container['service.car_wear']);
$fuelCalibration = new \App\Calibration\FuelCalibration($container['service.fuel_model']);

$container['service.race_weekend'] = new \App\Service\RaceWeekendService(
    $container['repo.race_history'],
    $container['repo.weekend_state'],
    $container['repo.standings'],
    $container['repo.economy_ledger'],
    $container['repo.track'],
    $wearCalibration,
    $fuelCalibration,
);

$container['controller.debrief'] = new \App\Controller\DebriefController(
    $container['service.debrief'],
    $container['service.race_weekend'],
    $container['service.authorize'],
    $container['twig'],
    $container['config'],
);

$container['service.season'] = new \App\Service\SeasonService(
    $container['repo.race_history'],
    $container['repo.weekend_state'],
    $container['repo.standings'],
    $container['repo.economy_ledger'],
    $container['repo.race_telemetry'],
    $container['repo.track'],
    $wearCalibration,
    $fuelCalibration,
    $container['repository.season_budget'],
);

$container['controller.engineer'] = new \App\Controller\EngineerController(
    $container['service.race_engineer'],
    $container['service.authorize'],
);

$container['service.standings'] = new \App\Service\StandingsService($container['repo.api_archive']);
$container['controller.standings'] = new \App\Controller\StandingsController(
    $container['service.standings'],
    $container['service.authorize'],
    $container['twig'],
    $container['config'],
);

$container['controller.season'] = new \App\Controller\SeasonController(
    $container['service.season'],
    $container['service.authorize'],
    $container['twig'],
    $container['config'],
);

$container['controller.admin_telemetry'] = new \App\Controller\AdminTelemetryController(
    $container['service.race_intelligence'],
    $container['service.authorize'],
    $container['twig'],
);

return $container;
