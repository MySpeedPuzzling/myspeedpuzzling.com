<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * These participants were found gone from the round's studio (StudioGuestPresence, dispatched by LostStudioGuests): their
 * invitations on air end with `connectionLostAt` - each looked at again under its row lock, so somebody thanked, invited
 * again or back meanwhile stays as they are. The handler answers the invitations it ended (HandledStamp).
 */
readonly final class EndLostStudioGuests
{
    /**
     * @param list<string> $participantIds
     */
    public function __construct(
        public string $roundId,
        public array $participantIds,
    ) {
    }
}
