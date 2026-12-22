<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\LoungeLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A host asks a person to the event day's stage (docs/features/online-competitions/venue-parts.md §3 "People on the
 * stage"): a StudioInvite with `place = stage` for the round their personal link is on that day (`roundId`), which they
 * answer on their own page within StudioInvite::EXPIRES_AFTER_SECONDS (AnswerStageInvite). `identity` = their id in the
 * day's hall (LiveVideoKeys::hallIdentityOf()), null = nobody could see or hear them (`not_in_room`). The handler answers
 * the new invitation; the controller then raises the stage's signals (StageInviteSignal, StageSignal).
 *
 * Under the event's StageLock and the day's LoungeLock (the stage's places and the lounge's rule of who may be in it -
 * the same keys, in the same order, as every stage guest's write).
 */
readonly final class AskToStage implements SerializedByLocks
{
    public function __construct(
        public string $inviteId,
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public string $participantId,
        public null|string $identity,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return [LoungeLock::key($this->scope)];
    }
}
