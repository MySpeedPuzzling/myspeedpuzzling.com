<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * "That guest was me" (docs/features/pairs-and-teams/guest-claims.md): the player asks the member whose pairs/teams
 * hold the guest to confirm it. Nothing changes until the member says yes (AnswerGuestLink).
 */
readonly final class ClaimGuestPlace
{
    public function __construct(
        public UuidInterface $requestId,
        public string $playerId,
        public string $memberPlayerId,
        public string $guestKey,
    ) {
    }
}
