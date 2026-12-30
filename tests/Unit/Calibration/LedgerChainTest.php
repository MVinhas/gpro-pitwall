<?php

declare(strict_types=1);

namespace App\Tests\Unit\Calibration;

use App\Calibration\LedgerChain;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LedgerChain::class)]
final class LedgerChainTest extends TestCase
{
    /** @return array{amount: int, balance_after: ?int} */
    private static function line(int $amount, ?int $after): array
    {
        return ['amount' => $amount, 'balance_after' => $after];
    }

    public function testTheEndsAreFoundWhateverTheOrder(): void
    {
        $lines = [self::line(-30, 170), self::line(0, 200), self::line(100, 200), self::line(100, null)];

        foreach ([$lines, array_reverse($lines)] as $read) {
            $chain = LedgerChain::of($read);
            self::assertSame([100, 170], [$chain->start, $chain->end]);
        }
    }

    public function testAMissingLineLeavesNoEnds(): void
    {
        $broken = LedgerChain::of([self::line(-30, 170), self::line(50, 90)]);
        $empty = LedgerChain::of([self::line(100, null)]);

        self::assertSame([null, null, null, null], [$broken->start, $broken->end, $empty->start, $empty->end]);
    }

    /** An update undone returns to a balance already seen: the ends stay the ends. */
    public function testAnUndoneUpdateIsPassedThrough(): void
    {
        $chain = LedgerChain::of([
            self::line(-40, 60), self::line(40, 100), self::line(-70, 30), self::line(-5, 25),
        ]);

        self::assertSame([100, 25], [$chain->start, $chain->end]);
    }
}
