<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What TidyOnlineTables did: the tables it closed (everybody out of their video rooms) and, of the open ones, who no longer
 * counts there (table id => participant ids, out of that room)
 */
final readonly class TidiedOnlineTables
{
    /**
     * @param list<string> $closed
     * @param array<string, list<string>> $leaving
     */
    public function __construct(
        public array $closed,
        public array $leaving,
    ) {
    }

    public function changedSomething(): bool
    {
        return $this->closed !== [] || $this->leaving !== [];
    }
}
