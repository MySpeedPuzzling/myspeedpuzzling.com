<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * An answer under a question (docs/features/home-feed/phase-5-puzzle-qa.md "Write path") - serialized per question with
 * the routing's key, so two answers at once see each other's bell row.
 */
readonly final class AnswerPuzzleQuestion implements SerializedByLock
{
    public function __construct(
        public string $entryId,
        public string $playerId,
        public string $questionId,
        public string $text,
    ) {
    }

    public function lockKey(): string
    {
        return 'puzzle-qa:' . strtolower($this->questionId);
    }
}
