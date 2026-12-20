<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * A guest joins the studio of a round (ApiVideoTokenController: the studio key of their camera device is made, they ask for
 * it right before joining): their invitation that is on air (`joined`) gets `onAirFrom`, the first time. Anything else - no
 * such invitation, a round or a participant we do not know - changes nothing.
 */
readonly final class RecordStudioGuestPresence
{
    public function __construct(
        public string $roundId,
        public string $participantId,
        public DateTimeImmutable $at,
    ) {
    }
}
