<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\OfficialTimeChoice;

/**
 * One ticked row of "Your official times" (docs/features/competitions-management/official-results.md "Several at once").
 * Each is dispatched for itself, never from another handler: a refused one takes none of the others back, and a second tap
 * on the button waits here until the first one is saved.
 */
readonly final class AddOfficialTimeToProfile implements SerializedByLock
{
    public function __construct(
        public UuidInterface $timeId,
        public string $playerId,
        public string $competitionId,
        // With the result the player saw
        public OfficialTimeChoice $choice,
        public bool $firstAttempt,
    ) {
    }

    /**
     * The player and the puzzle: two official times on one puzzle never pass each other either
     */
    public function lockKey(): string
    {
        return 'official-time-to-profile:' . strtolower($this->playerId) . ':' . $this->choice->puzzleId;
    }
}
