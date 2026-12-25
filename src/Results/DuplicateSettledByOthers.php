<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A result the player was asked about as saved twice, settled since by somebody else of the pair or team deleting
 * their copy - shown on "Review your results" for a while, so the player who comes from the e-mail is not left with
 * an empty page and no word on what happened (docs/features/duplicate-results.md, "Review page").
 *
 * The person who deleted is not named: they may be private or blocked for the player, and "somebody else" is enough.
 */
readonly final class DuplicateSettledByOthers
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public null|int $secondsToSolve,
        public null|DateTimeImmutable $solvedDay,
        public DateTimeImmutable $settledAt,
        public string $keptTimeId,
        // The puzzle's picture is kept secret for now: the page names the puzzle, nothing leads to it
        public bool $imageHidden = false,
    ) {
    }
}
