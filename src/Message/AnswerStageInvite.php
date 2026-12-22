<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\LoungeLock;
use SpeedPuzzling\Web\Value\StageGuestAnswer;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * The guest's answer to an invitation to the stage (venue-parts.md §3 "People on the stage"), from their own page:
 * - `join`: on the stage - their voice let in (a LiveVideoVoice, as a host's "Let speak") and they stand in the stage's
 *   spotlight; refused like the invitation for anybody still solving, taken out, outside the hall, and once
 *   StageGuests::MAX stand there;
 * - `decline`: "Not now";
 * - `leave`: "Leave the stage" - both taken back.
 * `identity`, `presenceRoundId`, `presenceKey`: the voice's, from the person's personal link (LiveVideoKeys::hallIdentityOf(),
 * as the lounge's own Microphone). Under the stage's and the lounge's locks, like AskToStage.
 */
readonly final class AnswerStageInvite implements SerializedByLocks
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $inviteId,
        public string $participantId,
        public StageGuestAnswer $answer,
        public null|string $identity = null,
        public null|string $presenceRoundId = null,
        public null|string $presenceKey = null,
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
