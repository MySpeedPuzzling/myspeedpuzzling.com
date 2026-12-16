<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the signed-in player looks after that has a page of its own (ViewerOrganizing): their organizations by name,
 * and whether they may change any league.
 */
readonly final class PlayerOrganizing
{
    /**
     * @param list<array{name: string, slug: string}> $organizations
     */
    public function __construct(
        public array $organizations = [],
        public bool $leagues = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->organizations === [] && $this->leagues === false;
    }
}
