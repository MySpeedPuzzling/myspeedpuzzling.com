<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The ticks "may solve it in advance" at the personal links (docs/features/online-competitions/venue-parts.md §7): of the
 * people the host was shown, the ticked ones may and the others may not (any more). Nobody who was not on the host's page
 * is touched, and a run that has started stays.
 */
readonly final class ChooseAdvanceSolvers implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $actingPlayerId,
        /** @var list<string> */
        public array $shownParticipantIds,
        /** @var list<string> */
        public array $chosenParticipantIds,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
