<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * An online round publishes its official results by itself (docs/features/online-competitions/venue-parts.md §2
 * "Publishing", Jan 2026-12-17): asked from the round's end on - queued by OnlineRoundEndSafetyNet with a delay, asked
 * again every PublishOnlineRoundWhenDoneHandler::ASK_EVERY_MS until it publishes or gives up. `endsAtMs` = the end it was
 * planned for: a round started, ended or reset again has a chain of its own, this one stops.
 *
 * Under the lock every official result write takes: the check (nothing waits for a host) and the publish are one with
 * the automatic confirmation, never between.
 */
readonly final class PublishOnlineRoundWhenDone implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public int $endsAtMs,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
