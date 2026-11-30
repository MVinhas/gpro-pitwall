<?php

declare(strict_types=1);

namespace App\Tests\Unit\Template;

use App\Engineer\SeasonObjective;
use App\Standings\SeasonStandings;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * The Standings screen renders from SeasonStandings' view data, including the
 * cases the class alone cannot show: a table with no row for the manager.
 */
#[CoversNothing]
final class StandingsTemplateTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $this->twig = new Environment(new ChainLoader([
            new ArrayLoader([
                'layout.twig' => '{% block content %}{% endblock %}',
                'partials/_nav.twig' => '',
            ]),
            new FilesystemLoader(dirname(__DIR__, 3) . '/templates'),
        ]));
    }

    /** @return array<string, mixed> */
    private static function payload(): array
    {
        $manager = static fn (int $pos, int $idm, array $finishes, string $colour = ''): array => [
            'name' => 'Manager ' . $pos, 'pos' => (string) $pos, 'IDM' => $idm, 'manBgColor' => $colour,
            'pts' => (string) array_sum(array_map(static fn (int $f): int => [1 => 10, 2 => 8][$f] ?? 6, $finishes)),
            'results' => array_pad(
                array_map(static fn (int $f): array => ['pos' => (string) $f, 'pts' => '0', 'grid' => '-'], $finishes),
                SeasonObjective::RACES,
                ['pos' => '-', 'pts' => '-', 'grid' => '-'],
            ),
        ];

        return ['group' => 'Rookie - 1', 'managers' => [
            $manager(1, 1, [1, 1, 1], SeasonObjective::GREEN),
            $manager(2, 2, [2, 2, 2], SeasonObjective::GREEN),
            $manager(3, 3, [3, 3, 3]),
        ]];
    }

    /** @param array<string, mixed> $view */
    private function render(array $view): string
    {
        return $this->twig->render('standings/index.twig', $view + ['fetched_at' => null]);
    }

    public function testATableWithoutTheManagersRowRendersWithANotice(): void
    {
        // Three races run: the chart would draw, and used to fail on an empty series.
        $view = SeasonStandings::build(self::payload(), null);
        self::assertNull($view['own']);
        self::assertSame(3, $view['races_run']);

        $html = $this->render($view);

        self::assertStringContainsString('data-standings-no-own', $html);
        self::assertStringContainsString('Race by race', $html);
        self::assertStringNotContainsString('id="stChart"', $html);
    }

    public function testTheFinalTableOfASeasonSaysSo(): void
    {
        $view = SeasonStandings::build(self::payload(), 2);

        self::assertStringNotContainsString('data-standings-final', $this->render($view));
        $html = $this->render(['final_table' => true, 'season' => 113] + $view);
        self::assertStringContainsString('data-standings-final', $html);
        self::assertStringContainsString('final table of Season 113', $html);
    }

    public function testColourMarksStateOnly(): void
    {
        // Blue is interactive or selected, emerald best, amber caution, red fails; the rest is ink.
        // Manager 2 can secure promotion alone (135 of the 140 points left), so the row shows that badge.
        $html = $this->render(SeasonStandings::build(self::payload(), 2));

        self::assertStringContainsString('bg-slate-100 text-slate-700">In your hands', $html);
        self::assertStringNotContainsString('bg-blue-100', $html, 'a status badge must not read as clickable');
        self::assertStringNotContainsString('text-red-700', $html, 'a signed gap needs no colour');
        self::assertStringContainsString('backdrop:bg-scrim', $html);
        self::assertStringNotContainsString('backdrop:bg-slate', $html);
    }

    public function testTheChartTakesItsColoursFromThemeTokens(): void
    {
        $html = $this->render(SeasonStandings::build(self::payload(), 2));
        $chart = substr($html, (int) strpos($html, 'id="stChart"'));

        self::assertStringContainsString('stroke-chart-you', $chart);
        self::assertStringContainsString('stroke-chart-1', $chart);
        self::assertDoesNotMatchRegularExpression('/(stroke|fill)="#[0-9a-f]{3,6}"/i', $chart);
        self::assertDoesNotMatchRegularExpression("/'#[0-9a-f]{6}'/i", $chart, 'no hex colour in the chart script');
    }

    public function testCardsUseTheSharedAccordionOpenOnlyWhenTheyNeedAttention(): void
    {
        $html = $this->render(SeasonStandings::build(self::payload(), 2));

        // A goal is still in play, so What it takes opens; the rest stay closed with a verdict.
        self::assertMatchesRegularExpression('/<details id="standings-goals" data-acc\s+open/', $html);
        foreach (['standings-rivals', 'standings-chart', 'standings-finishes', 'standings-races'] as $id) {
            $closed = '/<details id="' . $id . '" data-acc\s+class=/';
            self::assertMatchesRegularExpression($closed, $html, "{$id} starts closed");
        }
        self::assertSame(5, substr_count($html, 'group-open/acc:hidden'), 'every card carries a verdict');
        self::assertStringContainsString('3 of 17 races run · you P2', $html);
        self::assertStringNotContainsString('<details class="card group"', $html, 'no hand-rolled cards left');
    }

    public function testThePaceColumnComparesWithTheManagersAverage(): void
    {
        // Manager 2 averages 8; the P2 line needs less, so it reads On track, never "Not on pace".
        $view = SeasonStandings::build(self::payload(), 2);
        $p2 = array_values(array_filter($view['positions'], static fn (array $l): bool => $l['line_pos'] === 2))[0];
        self::assertSame(SeasonStandings::PACE_ON_TRACK, $p2['pace_status']);

        $html = $this->render($view);

        self::assertStringContainsString('On current pace</th>', $html);
        self::assertStringContainsString('On track</span>', $html);
        self::assertStringContainsString('you avg 8.0', $html);
        self::assertStringNotContainsString('Not on pace', $html);
        self::assertStringNotContainsString('Out of reach on pace', $html);
    }

    public function testChartSeriesIsAListWhenAZeroStartManagerRanksMidTable(): void
    {
        // A manager with no start ranked above one who has raced left a gap in filter's
        // keys, json_encode wrote an object, and the picker's series.filter() threw.
        $payload = self::payload();
        $idle = $payload['managers'][2];
        $idle['IDM'] = 9;
        $idle['pts'] = '0';
        $idle['results'] = array_fill(0, SeasonObjective::RACES, ['pos' => '-', 'pts' => '-', 'grid' => '-']);
        $payload['managers'][2]['pos'] = '4';
        array_splice($payload['managers'], 2, 0, [$idle]);

        $html = $this->render(SeasonStandings::build($payload, 2));

        $series = self::chartSeries($html);
        self::assertTrue(array_is_list($series));
        self::assertSame([1, 2, 3], array_column($series, 'id'));
    }

    public function testBeforeTheFirstRaceNothingReadsAsBehindPace(): void
    {
        $payload = self::payload();
        foreach ($payload['managers'] as $i => $manager) {
            $payload['managers'][$i]['pts'] = '0';
            $payload['managers'][$i]['results'] = array_fill(0, SeasonObjective::RACES, ['pos' => '-', 'pts' => '-', 'grid' => '-']);
        }

        $html = $this->render(SeasonStandings::build($payload, 2));

        self::assertMatchesRegularExpression('#On current pace</p>\s*<p class="t-value">—</p>\s*<p class="t-caption">After the first race</p>#', $html);
        self::assertStringNotContainsString('Behind pace', $html);
        self::assertDoesNotMatchRegularExpression('/\bP0\b/', $html);
    }

    /** @return list<array<string, mixed>> */
    private static function chartSeries(string $html): array
    {
        self::assertSame(1, preg_match('/id="stChart" data-series="([^"]*)"/', $html, $m));
        $series = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($series);

        return $series;
    }

    /** The template's payload with one manager's results emptied: in the table, no start. */
    private static function withoutStarts(int $index): array
    {
        $payload = self::payload();
        $payload['managers'][$index]['pts'] = '0';
        $payload['managers'][$index]['results'] = array_fill(0, SeasonObjective::RACES, ['pos' => '-', 'pts' => '-', 'grid' => '-']);

        return $payload;
    }

    public function testTheManagerWithNoStartIsStillInTheInteractiveChart(): void
    {
        $series = self::chartSeries($this->render(SeasonStandings::build(self::withoutStarts(2), 3)));

        self::assertSame([3], array_column(array_filter($series, static fn (array $s): bool => $s['me']), 'id'));
    }

    public function testARivalWithNoStartTakesNoChartSlot(): void
    {
        $html = $this->render(SeasonStandings::build(self::withoutStarts(2), 1));
        $series = self::chartSeries($html);

        // Every manager ticked by default has a line to draw, and the static chart draws only those.
        $ticked = array_column(array_filter($series, static fn (array $s): bool => $s['on']), 'id');
        self::assertSame([1, 2], $ticked);
        self::assertSame(1, preg_match('#<svg viewBox="-4 -4.*?</svg>#s', $html, $svg));
        self::assertSame(count($ticked), substr_count($svg[0], '<polyline'));
    }

    public function testBeforeTheFirstRaceTheFormSaysSo(): void
    {
        $payload = self::payload();
        foreach (array_keys($payload['managers']) as $i) {
            $payload['managers'][$i]['pts'] = '0';
            $payload['managers'][$i]['results'] = array_fill(0, SeasonObjective::RACES, ['pos' => '-', 'pts' => '-', 'grid' => '-']);
        }

        $html = $this->render(SeasonStandings::build($payload, 2));

        self::assertStringNotContainsString('last 0 races', $html);
        self::assertStringNotContainsString('Last 0', $html);
        self::assertStringNotContainsString('needs others', $html);
        self::assertMatchesRegularExpression('#Form</p>\s*<p class="t-value">—</p>#', $html);
    }

    public function testAFinishedSeasonCallsTheRivalsTheClosestInTheTable(): void
    {
        $manager = static fn (int $pos, int $finish): array => [
            'name' => 'Manager ' . $pos, 'pos' => (string) $pos, 'IDM' => $pos, 'manBgColor' => '',
            'pts' => (string) (17 * [1 => 10, 2 => 8, 3 => 6][$finish]),
            'results' => array_fill(0, SeasonObjective::RACES, ['pos' => (string) $finish, 'pts' => '0', 'grid' => '-']),
        ];
        $view = SeasonStandings::build(['group' => 'Rookie - 1', 'managers' => [$manager(1, 1), $manager(2, 2), $manager(3, 3)]], 2);

        $html = $this->render($view);

        self::assertStringContainsString('Closest in the table', $html);
        self::assertStringContainsString('The managers nearest you in the final table.', $html);
        self::assertStringNotContainsString('Direct rivals', $html);
        self::assertStringNotContainsString('in play', $html);
    }

    public function testTheManagersOwnTableShowsGoalsAndChart(): void
    {
        $html = $this->render(SeasonStandings::build(self::payload(), 2));

        self::assertStringNotContainsString('data-standings-no-own', $html);
        self::assertStringContainsString('What it takes', $html);
        self::assertStringContainsString('id="stChart"', $html);
    }
}
