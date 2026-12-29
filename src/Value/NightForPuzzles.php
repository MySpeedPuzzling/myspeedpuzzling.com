<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A night the organiser ticked in "Copy these puzzles to other nights", as their page showed it
 */
readonly final class NightForPuzzles
{
    public function __construct(
        public string $roundId,
        // The round's event - its rounds are locked before anything is read (CompetitionParticipantsLock)
        public string $competitionId,
        // RoundPuzzleSet::signature() of what the page said the night has
        public string $seen,
    ) {
    }
}
