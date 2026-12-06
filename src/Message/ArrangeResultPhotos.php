<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Writes a result's photos as the player put them (docs/features/result-photos.md §3): the first one is the cover
 * (`puzzle_solving_time.finished_puzzle_photo`, changed only when it is another one - PuzzleSolvingTime::coverPhotoArranged()),
 * the others are its `result_photo` rows in that order; rows of photos no longer listed go. Every photo is stored
 * already (StoreResultPhotos). The same photos twice change nothing.
 *
 * Under the result's lock: the form's save and its automatic resend arranging at once write one after the other.
 * The handler answers the paths of the photos it took off the result - their objects can go after the commit.
 */
readonly final class ArrangeResultPhotos implements SerializedByLock
{
    /**
     * @param list<array{path: string, metadata: null|array<mixed>}> $photos the cover first; empty = no photo at all
     */
    public function __construct(
        public string $solvingTimeId,
        public string $playerId,
        public array $photos,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-photos-' . strtolower($this->solvingTimeId);
    }
}
