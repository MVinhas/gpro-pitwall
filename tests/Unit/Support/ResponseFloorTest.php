<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Support\ResponseFloor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ResponseFloor::class)]
final class ResponseFloorTest extends TestCase
{
    /** @var list<int> */
    private array $waits = [];

    public function testFastWorkIsHeldForTheRestOfTheFloor(): void
    {
        $result = $this->floor(60.0)->run(static fn (): string => 'done');

        $this->assertSame('done', $result);
        $this->assertCount(1, $this->waits);
        $this->assertGreaterThan(59_000_000, $this->waits[0]);
        $this->assertLessThanOrEqual(60_000_000, $this->waits[0]);
    }

    public function testWorkSlowerThanTheFloorIsNotHeld(): void
    {
        $this->floor(0.001)->run(static function (): void {
            usleep(5_000);
        });

        $this->assertSame([], $this->waits);
    }

    public function testFailingWorkIsHeldToo(): void
    {
        try {
            $this->floor(60.0)->run(static fn () => throw new RuntimeException('boom'));
            $this->fail('The exception must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertCount(1, $this->waits);
    }

    private function floor(float $seconds): ResponseFloor
    {
        return new ResponseFloor($seconds, function (int $microseconds): void {
            $this->waits[] = $microseconds;
        });
    }
}
