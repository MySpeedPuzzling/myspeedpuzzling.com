<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One solve both people saved: the member's result with the guest, and the player's own copy of it
 * (docs/features/pairs-and-teams/guest-claims.md "One solve, one result"). Once the guest is the player, the
 * member's result stays and the player's copy goes - unless the copy carries something of its own.
 */
readonly final class GuestLinkDouble
{
    public function __construct(
        public string $ownTimeId,
        public string $keptTimeId,
        public string $puzzleId,
        public string $puzzleName,
        public null|int $ownSeconds,
        public null|int $keptSeconds,
        public DateTimeImmutable $solvedAt,
        // A comment or a photo of the player's own is never thrown away: such a copy stays, the player decides
        public bool $removable,
    ) {
    }
}
