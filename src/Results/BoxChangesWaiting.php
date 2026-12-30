<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What waits for a box, for the window "Suggest a change" (WaitingBoxChanges).
 */
readonly final class BoxChangesWaiting
{
    /**
     * @param array<string, string> $others Part of the window (WaitingBoxChanges::PLACES) => what somebody else suggested there, never who
     * @param list<OwnWaitingBoxChange> $own The oldest first
     * @param list<PuzzleOverview> $suggestedPuzzles What waits to be added, by anybody
     * @param list<string> $suggestedOut Ids of the puzzles somebody says do not belong in the box
     */
    public function __construct(
        public array $others,
        public array $own,
        public array $suggestedPuzzles,
        public array $suggestedOut,
        // False = so many of the viewer's own wait that only these are shown, without the form
        public bool $hasRoom,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->others === [] && $this->own === [];
    }
}
