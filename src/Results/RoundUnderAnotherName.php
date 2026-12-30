<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GeneratedRoundName;

/**
 * A place somebody holds in a round, or their turn on its waitlist, while they take over another name of the event
 * (GetRoundsUnderAnotherName)
 */
readonly final class RoundUnderAnotherName
{
    public function __construct(
        // The row of theirs that is let go of
        public string $participantId,
        public string $roundId,
        public string $name,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $generatedName,
        // Null = they wait for a place
        public null|string $entryId,
        public null|string $teamId,
        // Somebody else is in the pair or team
        public bool $isWithOthers,
        // The clock runs, times are sent to the judge here, and they have not sent theirs
        public bool $isRunningWithoutTheirTime,
    ) {
    }
}
