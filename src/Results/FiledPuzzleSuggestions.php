<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleProposalField;

/**
 * What became of one "Suggest a change" (SubmitPuzzleChangeRequestHandler): a picture of the box is a suggestion of its
 * own, so one form may file two.
 */
readonly final class FiledPuzzleSuggestions
{
    /**
     * @param int $count The suggestions waiting for a moderator now because of it
     * @param list<PuzzleProposalField> $waitedAlready What was left out, it waits for a moderator already
     */
    public function __construct(
        public int $count,
        public array $waitedAlready = [],
    ) {
    }
}
