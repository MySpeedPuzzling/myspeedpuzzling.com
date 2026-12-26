<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ComparisonSubjectBack;

/**
 * Undo of RemoveComparisonSubject and ClearComparisonLineUp: all of them, each in its old place, or none.
 */
readonly final class PutComparisonSubjectsBack implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        /** @var non-empty-list<ComparisonSubjectBack> */
        public array $subjects,
    ) {
    }

    public function lockKey(): string
    {
        return 'comparison-line-up-' . strtolower($this->playerId);
    }
}
