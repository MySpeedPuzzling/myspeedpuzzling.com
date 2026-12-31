<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * An organiser opens the list of the answers people have changed (registration.md "Own questions"). Their very first one, sent by the
 * participants sheet itself, sets the start.
 */
readonly final class LookAtChangedRegistrationAnswers implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'registration-look-' . strtolower($this->competitionId) . '-' . strtolower($this->playerId);
    }
}
