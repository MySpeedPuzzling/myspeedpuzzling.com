<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleBoxChangeOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

/**
 * A suggested change of a box as a moderator reads it (PuzzleBoxChangeReviews): while it waits, with the box as it is and
 * as it would be.
 */
readonly final class PuzzleBoxChangeReview
{
    // Up to so many puzzles are seen at one look, in the order of the box
    private const int SEEN_AT_ONCE = 8;

    /**
     * @param PuzzleBoxProposal $proposal While it waits, only what is still news to the box
     * @param list<array{kind: 'main_title'|'main_title_language'|'added'|'changed'|'removed', before: null|string, after: null|string}> $nameChanges
     * @param list<string> $lines All of it in short
     * @param list<string> $wentInLines Approved: what the box got
     * @param null|PuzzleBoxEditor $box As it is, null once decided
     * @param null|PuzzleBoxEditor $filledIn The same with the suggestion in it
     * @param list<PuzzleBoxOtherChange> $others What else waits for the box
     * @param null|DateTimeImmutable $splitAt When a part of the box became a box of its own after this was sent
     */
    public function __construct(
        public string $id,
        public PuzzleReportStatus $status,
        public DateTimeImmutable $submittedAt,
        public string $boxId,
        public string $boxName,
        public bool $boxExists,
        public null|string $reporterId,
        public null|string $reporterName,
        public null|string $reporterCode,
        public PuzzleBoxProposal $proposal,
        public PuzzleBoxNames $namesBefore,
        public array $nameChanges,
        public array $lines,
        public array $wentInLines = [],
        public null|PuzzleBoxEditor $box = null,
        public null|PuzzleBoxEditor $filledIn = null,
        public array $others = [],
        public null|DateTimeImmutable $splitAt = null,
        public null|DateTimeImmutable $decidedAt = null,
        // Null when it closed by itself, or the account is gone
        public null|string $decidedBy = null,
        public null|string $rejectionReason = null,
        public null|PuzzleBoxChangeOutdatedReason $outdatedReason = null,
        public bool $approvedWithChanges = false,
    ) {
    }

    public function isPending(): bool
    {
        return $this->status === PuzzleReportStatus::Pending;
    }

    public function currentPlace(string $puzzleId): null|PuzzleBoxPlace
    {
        return self::find($this->box->places ?? [], $puzzleId);
    }

    public function addedPlace(string $puzzleId): null|PuzzleBoxPlace
    {
        return self::find($this->proposal->toAdd, $puzzleId);
    }

    public function isRemoved(string $puzzleId): bool
    {
        return in_array(strtolower($puzzleId), $this->proposal->toRemove, true);
    }

    public function isAboutPuzzles(): bool
    {
        return $this->proposal->toAdd !== [] || $this->proposal->toRemove !== [];
    }

    /**
     * In a big box the changed ones first, so they are not looked for among twenty-four.
     *
     * @param list<PuzzleBoxPlace> $places
     * @return list<PuzzleBoxPlace>
     */
    public function changedFirst(array $places): array
    {
        if (count($places) <= self::SEEN_AT_ONCE) {
            return $places;
        }

        $isChanged = fn (PuzzleBoxPlace $place): bool => $this->addedPlace($place->puzzleId) !== null || $this->isRemoved($place->puzzleId);

        return [
            ...array_values(array_filter($places, $isChanged)),
            ...array_values(array_filter($places, static fn (PuzzleBoxPlace $place): bool => $isChanged($place) === false)),
        ];
    }

    /**
     * The form may show the puzzles in another order than the box has them: saved in the order of the box, new ones last, or
     * by their numbers.
     *
     * @param list<PuzzleBoxPlace> $places
     * @return list<PuzzleBoxPlace>
     */
    public function inBoxOrder(array $places): array
    {
        $position = array_flip(array_map(static fn (PuzzleBoxPlace $place): string => strtolower($place->puzzleId), $this->filledIn->places ?? []));
        usort($places, static fn (PuzzleBoxPlace $a, PuzzleBoxPlace $b): int => ($position[$a->puzzleId] ?? PHP_INT_MAX) <=> ($position[$b->puzzleId] ?? PHP_INT_MAX));

        return PuzzleBoxPlace::inNumberOrder($places);
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     */
    private static function find(array $places, string $puzzleId): null|PuzzleBoxPlace
    {
        return array_find($places, static fn (PuzzleBoxPlace $place): bool => strtolower($place->puzzleId) === strtolower($puzzleId));
    }
}
