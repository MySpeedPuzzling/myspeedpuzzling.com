<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * Somebody the player solved pair/team puzzles with. A private player the viewer may not see is masked: it carries the
 * number of shared solves and nothing else - no id, no code, no name, no avatar (.claude/rules/queries.md).
 */
readonly final class RecapCoPuzzler
{
    public function __construct(
        public null|string $playerId,
        public null|string $code,
        public null|string $name,
        public null|string $avatar,
        public int $solves,
        public bool $isMasked,
    ) {
    }

    public static function masked(int $solves): self
    {
        return new self(null, null, null, null, $solves, true);
    }
}
