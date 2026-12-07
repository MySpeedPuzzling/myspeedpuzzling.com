<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

/**
 * Milliseconds per step of one computation of the popular view (PopularPuzzles) - what the refresh command prints.
 * Made for one computation and thrown away: never a service.
 */
final class PopularPuzzlesTimings
{
    /** @var array<string, float> */
    private array $milliseconds = [];

    /**
     * @template T
     * @param callable(): T $step
     * @return T
     */
    public function measure(string $label, callable $step): mixed
    {
        $started = hrtime(true);

        try {
            return $step();
        } finally {
            $this->milliseconds[$label] = ($this->milliseconds[$label] ?? 0.0) + (hrtime(true) - $started) / 1_000_000;
        }
    }

    /**
     * @return array<string, float>
     */
    public function all(): array
    {
        return $this->milliseconds;
    }
}
