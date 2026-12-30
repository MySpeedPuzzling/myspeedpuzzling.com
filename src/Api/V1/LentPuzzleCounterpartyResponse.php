<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * The other side of a lend/borrow entry - the holder of a lent puzzle, the
 * owner of a borrowed one. Only what the website's list shows: the player's
 * id when they are a registered player (null for a person entered by name
 * only, or for a returned puzzle with no holder) and the display name (the
 * registered player's name or, without one, "#" and their code, the free-text
 * name, or "" for a returned puzzle). To anybody but the list's owner a name
 * typed by hand, and a player this viewer may not see, is null and "" as well.
 */
final class LentPuzzleCounterpartyResponse
{
    public function __construct(
        public null|string $playerId,
        public string $name,
    ) {
    }
}
