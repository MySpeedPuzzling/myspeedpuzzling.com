<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What waits for a puzzle in words, for the form "Suggest a change" (WaitingSuggestionWords::forForm()): under each part
 * of the form what somebody else suggested - never who - and what the viewer did, which they may take back.
 */
readonly final class WaitingSuggestions
{
    /**
     * @param array<string, string> $others part of the form (PuzzleProposalField::formPlace()) => what waits there
     * @param list<OwnWaitingSuggestion> $own the viewer's own, the oldest first
     */
    public function __construct(
        public array $others = [],
        public array $own = [],
    ) {
    }
}
