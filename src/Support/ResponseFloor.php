<?php

declare(strict_types=1);

namespace App\Support;

use Closure;

/**
 * Holds an answer back until a minimum time has passed, so work that only
 * happens in one of two cases (sending an email) cannot be told apart by how
 * long the answer took. Work slower than the floor is not hidden: set it above
 * what the slow case normally takes.
 */
final readonly class ResponseFloor
{
    /** @param (Closure(int): void)|null $sleep receives microseconds */
    public function __construct(
        private float $seconds,
        private ?Closure $sleep = null,
    ) {
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function run(Closure $work): mixed
    {
        $startedAt = hrtime(true);
        try {
            return $work();
        } finally {
            $elapsed = intdiv(hrtime(true) - $startedAt, 1000);
            $remaining = (int) ($this->seconds * 1_000_000) - $elapsed;
            if ($remaining > 0) {
                $this->sleep === null ? usleep($remaining) : ($this->sleep)($remaining);
            }
        }
    }
}
