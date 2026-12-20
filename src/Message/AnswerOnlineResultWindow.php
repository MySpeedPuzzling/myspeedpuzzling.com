<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The window after Done answered (docs/features/online-competitions/venue-parts.md §1 "First try", "The photo"): "Was
 * it your first time with this puzzle?" (Yes / No, never preselected), the finish photo kept or removed, and "Show to
 * others". Each null = not part of this answer. Stored on the round's online entry (OnlineEntry::$resultFirstTry,
 * $resultPhotoChoice, $resultPhotoPublic) and applied to the result after the commit (AddOnlineResultToProfile) - while
 * the player has not edited it on its own page, and only by the player whose profile it is on (the handler).
 */
readonly final class AnswerOnlineResultWindow implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public null|bool $firstTry = null,
        public null|bool $keepPhoto = null,
        public null|bool $photoPublic = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
