<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Service\WearAdvisorService;

/**
 * Whether GPRO lets the car, as it is now, run a testing session, and whether one is worth asking about.
 */
final readonly class TestingGate
{
    public const string CLOSED = 'closed';
    public const string ROOKIE = 'rookie';
    public const string BLOCKED = 'blocked';
    public const string OPEN = 'open';

    /**
     * @param list<array{part: string, wear: int}> $blocking
     */
    public function __construct(
        public string $state,
        public array $blocking = [],
    ) {
    }

    /**
     * @param array<string, float|int> $startWear part label => start wear %
     */
    public static function decide(bool $sessionOpen, ?string $division, array $startWear): self
    {
        if (!$sessionOpen) {
            return new self(self::CLOSED);
        }
        if ($division === 'Rookie') {
            return new self(self::ROOKIE);
        }

        $blocking = [];
        foreach ($startWear as $part => $wear) {
            $percent = WearAdvisorService::percent((float) $wear);
            if ($percent > 90) {
                $blocking[] = ['part' => $part, 'wear' => $percent];
            }
        }

        return $blocking === [] ? new self(self::OPEN) : new self(self::BLOCKED, $blocking);
    }
}
