<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * The artists a player typed into the add-result form for the new puzzle it created (docs/features/artists/README.md
 * "P3"), dispatched by AddFormArtists after the result is saved - in a transaction of its own, never part of the
 * result's save. Applies only while the puzzle is waiting for approval, was added by this player and still has no
 * artists: a resend, or a crafted request, never changes an approved puzzle, somebody else's, or artists already set.
 */
readonly final class SetNewPuzzleArtists implements SerializedByLock
{
    /**
     * @param list<string> $artists the submitted values in order (ArtistChoices: an id, `new:<name>` or a plain name)
     */
    public function __construct(
        public string $puzzleId,
        public string $playerId,
        public array $artists,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
