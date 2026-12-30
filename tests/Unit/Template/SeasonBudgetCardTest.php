<?php

declare(strict_types=1);

namespace App\Tests\Unit\Template;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

#[CoversNothing]
final class SeasonBudgetCardTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $budget
     */
    private function html(?array $budget, int $season = 107, int $latest = 107, bool $over = false): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));

        return $twig->render('season/_budget.twig', [
            'budget' => $budget,
            'budget_over' => $over,
            'season' => $season,
            'seasons' => [$latest, $latest - 1],
        ]);
    }

    /** @param array<string, mixed>|null $budget */
    private function text(?array $budget, int $season = 107, int $latest = 107): string
    {
        return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($this->html($budget, $season, $latest)), ENT_QUOTES));
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $end
     * @param list<string> $partial
     * @return array<string, mixed>
     */
    private static function budget(array $row = [], array $end = [], array $partial = [], string $target = 'End above $4M'): array
    {
        return [
            'season' => 107,
            'race' => 8,
            'computed_at' => '2026-10-27 10:00:00',
            'plan' => ['ctr' => 41, 'partial' => $partial],
            'view' => [
                'as_of' => 'As of race 8',
                'target' => $target,
                'end' => array_merge(['value' => 'About $57M', 'note' => '', 'tone' => 'ink'], $end),
                'rows' => [array_merge([
                    'race' => 9, 'track' => 'Monza',
                    'replaced' => [['part' => 'Engine L5', 'cost' => '$180k'], ['part' => 'Gearbox L4', 'cost' => 'free']],
                    'replaced_none' => '—',
                    'running' => '$300k', 'income' => '$900k',
                    'balance' => '$4.4M', 'balance_note' => '', 'tone' => 'ink',
                ], $row)],
                'partial' => implode(', ', $partial),
            ],
        ];
    }

    public function testRendersRowsAndHeader(): void
    {
        $html = $this->html(self::budget());
        $text = $this->text(self::budget());

        $this->assertStringContainsString('id="season-budget"', $html);
        $this->assertStringContainsString('Budget to season end', $text);
        $this->assertStringContainsString("As of race 8 · the engineer's plan, with CTR 41 this race", $text);
        $this->assertStringContainsString('End above $4M', $text);
        $this->assertStringContainsString('Season ends on About $57M', $text);
        $this->assertStringContainsString('Monza', $text);
        $this->assertStringContainsString('Engine L5 · $180k, Gearbox L4 · free', $text);
        $this->assertStringContainsString('$4.4M', $text);
        $this->assertStringContainsString(
            "Parts at today's prices, each at the level the plan fits; income follows the car's strength and risk from "
                . "this season's average prize money.",
            $text,
        );
        $this->assertStringNotContainsString('Forecast partial', $text);
        foreach (['Race', 'Track', 'Replaced', 'Running', 'Income', 'Balance after'] as $header) {
            $this->assertStringContainsString($header, $text);
        }
    }

    public function testTrackRunningAndIncomeAreHiddenOnMobile(): void
    {
        $html = $this->html(self::budget());

        $this->assertSame(6, substr_count($html, 'hidden sm:table-cell'));
        $this->assertMatchesRegularExpression('/<th class="[^"]*hidden sm:table-cell[^"]*">Track<\/th>/', $html);
        $this->assertMatchesRegularExpression('/<th class="[^"]*hidden sm:table-cell[^"]*">Running<\/th>/', $html);
        $this->assertMatchesRegularExpression('/<th class="[^"]*hidden sm:table-cell[^"]*">Income<\/th>/', $html);
    }

    public function testReplacedCostsAreHiddenOnMobile(): void
    {
        $html = $this->html(self::budget());

        $this->assertMatchesRegularExpression('/Engine L5<span class="hidden sm:inline"> · \$180k<\/span>/', $html);
        $this->assertMatchesRegularExpression('/Gearbox L4<span class="hidden sm:inline"> · free<\/span>/', $html);
    }

    public function testTheSectionClearsTheStickyTabBar(): void
    {
        $this->assertMatchesRegularExpression('/<section id="season-budget" class="[^"]*scroll-mt-16/', $this->html(self::budget()));
    }

    public function testAnotherSeasonsPlanNamesItsSeason(): void
    {
        $budget = self::budget();
        $budget['view']['as_of'] = 'Season 108 · as of race 1';

        $this->assertStringContainsString(
            "Season 108 · as of race 1 · the engineer's plan, with CTR 41 this race",
            $this->text($budget),
        );
    }

    public function testBelowTargetIsAmberWithWords(): void
    {
        $html = $this->html(self::budget(['balance_note' => ' · below target', 'tone' => 'amber']));

        $this->assertMatchesRegularExpression('/text-amber-700[^>]*>\s*\$4\.4M · below target/', $html);
    }

    public function testNegativeIsRedWithWords(): void
    {
        $html = $this->html(self::budget(['balance' => '-$50k', 'balance_note' => ' · negative', 'tone' => 'red']));

        $this->assertMatchesRegularExpression('/text-red-700[^>]*>\s*-\$50k · negative/', $html);
    }

    public function testOverBudgetIsRedAndTaxIsSaid(): void
    {
        $red = $this->html(self::budget(end: ['value' => 'Over budget by $250k', 'tone' => 'red']));
        $taxed = $this->text(self::budget(end: ['note' => 'after $2.2M of season-end tax']));

        $this->assertMatchesRegularExpression('/text-red-700[^>]*>\s*Over budget by \$250k/', $red);
        $this->assertStringContainsString('About $57M after $2.2M of season-end tax', $taxed);
    }

    public function testPartialForecastIsNamed(): void
    {
        $text = $this->text(self::budget(partial: ['income', 'part prices']));

        $this->assertStringContainsString('Forecast partial: income, part prices', $text);
    }

    public function testEmptyStateWhenNoBudget(): void
    {
        $html = $this->html(null);
        $text = $this->text(null);

        $this->assertStringContainsString('No budget yet', $text);
        $this->assertMatchesRegularExpression('/id="season-budget" class="[^"]*scroll-mt-16/', $html);
        $this->assertStringContainsString("Open the Engineer tab once the season's costs are known to build the forecast.", $text);
        $this->assertStringNotContainsString('Budget to season end', $text);
        $this->assertStringNotContainsString('<table', $html);
    }

    public function testAPastSeasonShowsNothing(): void
    {
        $this->assertSame('', trim($this->html(null, 106, 107)));
    }

    public function testASpentPlanShowsNothing(): void
    {
        $this->assertSame('', trim($this->html(null, over: true)));
    }

    public function testARaceWithoutSwapsReadsADash(): void
    {
        $this->assertStringContainsString('Monza — $300k', $this->text(self::budget(['replaced' => []])));
    }
}
