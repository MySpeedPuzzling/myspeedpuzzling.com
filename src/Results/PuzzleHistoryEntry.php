<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleHistoryEntryKind;

/**
 * One line of a puzzle's history: who decided what about it, when, and what it changed.
 */
readonly final class PuzzleHistoryEntry
{
    /**
     * @param list<PuzzleHistoryChange> $changes What the decision changed on the puzzle, before and after
     * @param list<PuzzleHistoryChange> $proposal What a change request proposed (as it was, as proposed) - shown when
     *                                           it was rejected, or when the approval did not record what it changed
     * @param null|list<string> $appliedFields Older approvals recorded only which proposed fields were applied
     * @param list<PuzzleHistoryPuzzle> $puzzles The other puzzles of a merge
     * @param bool $joinedByAdder The player who had just added the merged puzzle joined the two, no moderator (MergeDecisionSource::JustAdded)
     * @param array<string, int> $movedRecords What a merge moved onto this puzzle - label => count
     */
    public function __construct(
        public PuzzleHistoryEntryKind $kind,
        public DateTimeImmutable $at,
        public null|string $byId,
        public null|string $byName,
        public null|string $byCode,
        public bool $viaInternalApi,
        public null|string $note,
        public array $changes = [],
        public array $proposal = [],
        public null|array $appliedFields = null,
        public null|string $changeRequestId = null,
        public null|string $mergeRequestId = null,
        public null|string $proposedById = null,
        public null|string $proposedByName = null,
        public null|string $proposedByCode = null,
        public array $puzzles = [],
        public array $movedRecords = [],
        // Brand lines: the brand approved, or the brand merged away and the one it went into
        public null|string $brandName = null,
        public null|string $intoBrandName = null,
        public null|string $brandChoice = null,
        // The decision log's row - what "Restore this picture" names (RestorePuzzleImage)
        public null|string $decisionId = null,
        // The picture this decision replaced - the one "Restore this picture" puts back; null when it replaced none
        public null|string $previousImage = null,
        // Its copy in the originals archive, when the approval of an image pipeline proposal kept one
        // (PuzzleOriginalImageArchive) - restored from there first
        public null|string $previousImageArchivePath = null,
        // The box picture this decision replaced or took away - "Use as the box picture" brings it back
        public null|string $previousBoxImage = null,
        // Who had added that one - null when nobody is known (an account deleted by then, a line older than this)
        public null|string $previousBoxAddedById = null,
        public bool $joinedByAdder = false,
    ) {
    }

    /**
     * This line replaced the main picture and changed the box picture in one save, and the puzzle still has what it left -
     * "Put both pictures back" undoes it.
     */
    public function leftBothPictures(null|string $mainNow, null|string $boxNow): bool
    {
        if ($this->decisionId === null || $this->previousImage === null) {
            return false;
        }

        $left = [];

        foreach ($this->changes as $change) {
            $left[$change->label] = $change->after;
        }

        $main = PuzzleHistoryChange::label('image');
        $box = PuzzleHistoryChange::label('boxImage');

        return array_key_exists($box, $left) && ($left[$main] ?? null) === $mainNow && $left[$box] === $boxNow;
    }
}
