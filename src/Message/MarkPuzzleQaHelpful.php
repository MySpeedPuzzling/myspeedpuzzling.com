<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Helpful" on an answer or a tip, on or off (docs/features/home-feed/phase-5-puzzle-qa.md D-helpful). The asker's mark
 * on an answer tells its author once.
 */
readonly final class MarkPuzzleQaHelpful implements SerializedByLock
{
    public function __construct(
        public string $entryId,
        public string $playerId,
        public bool $on,
    ) {
    }

    public function lockKey(): string
    {
        return 'puzzle-qa-helpful:' . strtolower($this->entryId);
    }
}
