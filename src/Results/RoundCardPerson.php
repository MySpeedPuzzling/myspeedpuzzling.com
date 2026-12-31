<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * Somebody in a round who wants its card (GetRoundCard)
 */
readonly final class RoundCardPerson
{
    public function __construct(
        public string $playerId,
        public null|string $locale,
        public string $participantId,
        // Null = in a round of pairs or teams without one yet
        public null|RoundEntryRef $entry,
        // The name of their table or its number, only where players see it on the site
        public null|string $table,
        // As the organisers have it, published or not
        public null|int $resultSeconds,
        // "Your round starts soon" comes with a sound
        public bool $hearsReminders,
    ) {
    }
}
