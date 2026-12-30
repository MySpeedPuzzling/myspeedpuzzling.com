<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * One result of the viewer on a round's puzzle, as "Add to my profile" of the published official results needs it
 * (GetPublishedRoundResults::viewerTimesInRound()).
 */
readonly final class ViewerTimeInRound
{
    public function __construct(
        // The result's id - of a waiting one the id it will have once it is shown
        public string $timeId,
        public string $puzzleId,
        // null = unfinished (or without a time)
        public null|int $seconds,
        public null|int $piecesPlaced,
        // The result belongs to this very round - false: to its event only (or, waiting, to no event), no round holds it
        public bool $inRound,
        // Saved with "Don't show this result yet" and not shown so far (docs/features/hidden-results.md)
        public bool $waiting,
    ) {
    }

    /**
     * The time of the entry - or the pieces placed of an unfinished one
     */
    public function hasResultOf(RoundEntryResult $result): bool
    {
        return $this->has($result->seconds, $result->piecesPlaced);
    }

    public function has(null|int $seconds, null|int $piecesPlaced): bool
    {
        return $this->seconds !== null
            ? $this->seconds === $seconds
            : $this->piecesPlaced !== null && $seconds === null && $this->piecesPlaced === $piecesPlaced;
    }
}
