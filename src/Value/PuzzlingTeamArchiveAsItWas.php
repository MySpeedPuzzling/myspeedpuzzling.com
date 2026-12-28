<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * A member who had archived a pair or team that was deleted (PuzzlingTeamAsItWas).
 */
readonly final class PuzzlingTeamArchiveAsItWas
{
    public function __construct(
        public string $playerId,
        public DateTimeImmutable $archivedAt,
    ) {
    }
}
