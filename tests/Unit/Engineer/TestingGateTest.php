<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\TestingGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TestingGate::class)]
final class TestingGateTest extends TestCase
{
    public function testClosedWhenNoSession(): void
    {
        self::assertSame(TestingGate::CLOSED, TestingGate::decide(false, 'Pro', ['Brakes' => 10])->state);
    }

    public function testRookieNeverTests(): void
    {
        self::assertSame(TestingGate::ROOKIE, TestingGate::decide(true, 'Rookie', [])->state);
    }

    public function testNinetyDoesNotBlockNinetyPointOneDoes(): void
    {
        self::assertSame(TestingGate::OPEN, TestingGate::decide(true, 'Pro', ['Brakes' => 90.0])->state);

        $blocked = TestingGate::decide(true, 'Pro', ['Brakes' => 90.1]);
        self::assertSame(TestingGate::BLOCKED, $blocked->state);
        self::assertSame([['part' => 'Brakes', 'wear' => 91]], $blocked->blocking);
    }

    public function testSeveralBlockingPartsKeepTheirOrder(): void
    {
        $gate = TestingGate::decide(true, null, ['Engine' => 95, 'Brakes' => 91.5, 'Gearbox' => 40, 'Tyres' => 99]);

        self::assertSame(
            [
                ['part' => 'Engine', 'wear' => 95],
                ['part' => 'Brakes', 'wear' => 92],
                ['part' => 'Tyres', 'wear' => 99],
            ],
            $gate->blocking,
        );
    }
}
