<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * A side's best teams in table order.
 */
final class LeagueSideTopResponse
{
    /** @var array<string> */
    public array $teams;

    /**
     * @param array<string> $teams
     */
    public function __construct(
        public string $side,
        array $teams,
    ) {
        $this->teams = $teams;
    }
}
