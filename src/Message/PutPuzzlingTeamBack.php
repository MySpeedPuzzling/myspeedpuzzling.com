<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\PuzzlingTeamAsItWas;

/**
 * Undo after a pair or team without results was deleted (docs/features/undo.md).
 */
readonly final class PutPuzzlingTeamBack
{
    public function __construct(
        public string $playerId,
        public PuzzlingTeamAsItWas $team,
    ) {
    }
}
