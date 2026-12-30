<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\WeekendPlanner;
use App\Tests\Support\ArrayCache;
use App\Tests\Support\Weekends;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WeekendPlanner::class)]
final class WeekendPlannerTest extends TestCase
{
    public function testAWeekendIsSolvedOnceAndReadBackTheSame(): void
    {
        $cache = new ArrayCache();
        $planner = Weekends::planner($cache);
        $first = $planner->advise(Weekends::problem([], 5));
        $again = $planner->advise(Weekends::problem([], 5));

        self::assertEquals($first, $again);
    }

    public function testAnyChangeToTheWeekendIsAnotherPlan(): void
    {
        $planner = Weekends::planner(new ArrayCache());
        $skip = $planner->advise(Weekends::problem(['testing' => 'skip'], 5));
        $do = $planner->advise(Weekends::problem(['testing' => 'do'], 5));

        self::assertSame('none', $skip->plan()['test']);
        self::assertNotSame('none', $do->plan()['test']);
    }

    /** Asked at the plan's own risk without a test, the reopened solver gives the plan's own answer. */
    public function testAReopenedPlanAgreesWithItself(): void
    {
        $planner = Weekends::planner();
        $advice = $planner->advise(Weekends::problem([
            'testing' => 'skip', 'smoking' => 'skip', 'parts' => Weekends::parts(['Engine' => 78, 'Brakes' => 70]),
        ]));
        $solver = $planner->reopen($advice);

        foreach ($advice->moves(['free_downgrade', 'downgrade', 'sidegrade']) as $part => $step) {
            self::assertSame($step, $solver->swapAt($advice->plan(), $part, $advice->plan()['ctr'], 0.0), $part);
        }
        self::assertSame(0, $solver->costOfWear($advice->plan(), static fn (): float => 0.0));
    }
}
