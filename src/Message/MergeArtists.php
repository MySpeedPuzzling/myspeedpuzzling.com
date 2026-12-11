<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * A moderator folds a duplicate artist into another one (ArtistMerger, docs/features/artists/README.md). It changes the
 * artists of the duplicate's puzzles, so it holds each of their record locks too (PuzzleRecordVersion::lockKey()) -
 * the ids read before the dispatch (GetArtists::puzzleIdsOf()); a puzzle that got the artist in between is refused by
 * the handler, never changed unlocked.
 */
readonly final class MergeArtists implements SerializedByLocks
{
    public function __construct(
        // The duplicate - deleted by the merge
        public string $artistId,
        // The artist that stays
        public string $intoArtistId,
        public string $moderatorId,
        /** @var list<string> The duplicate's puzzles when the merge was asked for */
        public array $puzzleIds = [],
        // The duplicate's names stay findable as other names of the survivor - off for a typo nobody should find
        public bool $keepNames = true,
    ) {
    }

    public function moreLockKeys(): array
    {
        return array_map(PuzzleRecordVersion::lockKey(...), $this->puzzleIds);
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
