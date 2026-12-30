<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\SeasonMix;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SeasonMix::class)]
final class SeasonMixTest extends TestCase
{
    public function testMoneyGoesToTheSeasonThatReturnsTheMost(): void
    {
        $columns = [
            'Engine' => [['worth' => 0.0, 'uses' => [0.0]], ['worth' => 6.0, 'uses' => [2.0]]],
            'Brakes' => [['worth' => 0.0, 'uses' => [0.0]], ['worth' => 4.0, 'uses' => [2.0]]],
        ];

        $split = SeasonMix::split($columns, [3.0], [100.0]);

        // All of the Engine's season and half of the Brakes': another unit would buy two more.
        self::assertEqualsWithDelta(8.0, $split['worth'], 1e-6);
        self::assertEqualsWithDelta([2.0], $split['prices'], 1e-6);
        self::assertEqualsWithDelta(['Engine' => 2.0, 'Brakes' => 0.0], $split['parts'], 1e-6);
        self::assertEqualsWithDelta(
            6.0,
            SeasonMix::worth($columns, [3.0], [100.0], ['Engine' => 1, 'Brakes' => 0]),
            1e-6,
        );
        self::assertSame(
            ['Engine' => 1, 'Brakes' => 0],
            self::whole($columns, [3.0], [100.0]),
        );
    }

    public function testWithNothingThatFitsItGoesOverByTheLeast(): void
    {
        $columns = ['Engine' => [['worth' => 50.0, 'uses' => [9.0]], ['worth' => 0.0, 'uses' => [4.0]]]];

        $split = SeasonMix::split($columns, [1.0], [1_000.0]);

        self::assertEqualsWithDelta(-3_000.0, $split['worth'], 1e-6);
        self::assertSame(['Engine' => 1], self::whole($columns, [1.0], [1_000.0]));
    }

    public function testNothingIsPickedThatDoesNotBeatWhatThereIs(): void
    {
        $columns = ['Engine' => [['worth' => 5.0, 'uses' => [1.0]], ['worth' => 9.0, 'uses' => [2.0]]]];

        self::assertNull(self::whole($columns, [1.0], [100.0], 5.0));
        self::assertSame(['Engine' => 0], self::whole($columns, [1.0], [100.0], 4.9));
    }

    /**
     * @param array<string, non-empty-list<array{worth: float, uses: list<float>}>> $columns
     * @param list<float> $room
     * @param list<float> $fine
     * @return ?array<string, int>
     */
    private static function whole(array $columns, array $room, array $fine, float $beat = -INF): ?array
    {
        $tries = 1_000;

        return SeasonMix::whole($columns, $room, $fine, $beat, $tries);
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= 60; $seed++) {
            yield 'mix ' . $seed => [$seed];
        }
    }

    /** Against every combination of seasons, tried one by one. */
    #[DataProvider('seeds')]
    public function testNothingBeatsTheLimitAndTheWholePickIsTheBest(int $seed): void
    {
        mt_srand($seed);
        $columns = [];
        foreach (['Engine', 'Brakes', 'Gearbox', 'Chassis'] as $part) {
            for ($k = 0; $k < 5; $k++) {
                $spend = [];
                $sum = 0.0;
                for ($r = 0; $r < 4; $r++) {
                    $sum += mt_rand(0, 40) / 10;
                    $spend[] = $sum;
                }
                $columns[$part][] = ['worth' => $sum * mt_rand(5, 20) / 10, 'uses' => $spend];
            }
        }
        $room = [mt_rand(20, 60) / 10, mt_rand(60, 120) / 10, mt_rand(100, 200) / 10, mt_rand(150, 300) / 10];
        $fine = array_fill(0, 4, 1_000.0);
        $best = -INF;
        for ($n = 0; $n < 5 ** 4; $n++) {
            $best = max($best, SeasonMix::worth($columns, $room, $fine, [
                'Engine' => $n % 5,
                'Brakes' => intdiv($n, 5) % 5,
                'Gearbox' => intdiv($n, 25) % 5,
                'Chassis' => intdiv($n, 125),
            ]));
        }
        $split = SeasonMix::split($columns, $room, $fine);
        $pick = self::whole($columns, $room, $fine);

        self::assertLessThanOrEqual($split['worth'] + 1e-6, $best);
        self::assertNotNull($pick);
        self::assertEqualsWithDelta($best, SeasonMix::worth($columns, $room, $fine, $pick), 1e-5);

        // The prices prove the limit: at them, no season is worth more than its part adds.
        $limit = array_sum($split['parts']);
        foreach ($split['prices'] as $r => $price) {
            $limit += $price * $room[$r];
            self::assertLessThanOrEqual($fine[$r] + 1e-6, $price);
        }
        self::assertEqualsWithDelta($split['worth'], $limit, 1e-6);
        foreach ($columns as $part => $seasons) {
            foreach ($seasons as $season) {
                self::assertLessThanOrEqual(
                    $split['parts'][$part] + 1e-6,
                    $season['worth'] - SeasonMix::priced($season, $split['prices']),
                );
            }
        }
    }
}
