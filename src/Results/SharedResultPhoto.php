<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzleCardLines;

/**
 * One photo of the photo grids (docs/features/result-photos.md "As built: phase 3"): a result shown to others,
 * its photo at `$position` (1 = the cover) and every photo of that result in order - the viewer opens on all of them.
 * The player is the result's tracker (who owns its "Show to others" switch); a row is never masked - a result with
 * anybody masked for the viewer is not listed at all.
 */
readonly final class SharedResultPhoto
{
    /**
     * @param non-empty-list<string> $resultPhotos
     */
    public function __construct(
        public string $timeId,
        public string $path,
        public int $position,
        public array $resultPhotos,
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        public null|string $playerAvatar,
        public null|CountryCode $playerCountry,
        public string $puzzleId,
        public string $puzzleName,
        public DateTimeImmutable $solvedAt,
        public DatePrecision $solvedAtPrecision = DatePrecision::Day,
        // Only an event team's Community tab lists a finish it hid from the event (docs/features/galleries.md §3.3) -
        // marked, so the team can show it again; everybody else never gets one
        public bool $hiddenFromEvent = false,
        // Only a player's own lists, and only for the people in the result: the player hid it from their profile
        // (docs/features/result-photos.md "Hide from my profile") - marked; everybody else never gets one
        public bool $hiddenFromProfile = false,
        // What a caption's link says of the puzzle's card (docs/features/puzzle-card.md); an event's list has no captions of puzzles
        public null|int $piecesCount = null,
        public null|string $brandName = null,
        // The viewer's own times on the puzzle, never the player's of the photo
        public null|PuzzleCardLines $cardLines = null,
    ) {
    }

    public function isCover(): bool
    {
        return $this->position === 1;
    }
}
