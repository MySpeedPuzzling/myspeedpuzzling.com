<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\TeamToRegister;

/**
 * A player registers for rounds of an event, adds some or gives some back (docs/features/competitions-management/
 * registration.md "Per round"). It says only what changes: a round of theirs named in neither list stays as it is.
 * Takes turns with every other write to the event's participants - the last place of a round is given once.
 */
readonly final class ChooseRegistrationRounds implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        /** @var list<string> */
        public array $addRoundIds,
        /** @var list<string> */
        public array $cancelRoundIds = [],
        public null|string $divisionId = null,
        /** @var list<string> payments (RoundPayment::$id) the player was told of and said yes to losing */
        public array $releasedPayments = [],
        // "Not on the list?" - a name of the organiser's list they were connected to is not them and is let go of
        public bool $notOnTheList = false,
        // To what the organiser asks - only the first choice is asked
        public RegistrationAnswers $answers = new RegistrationAnswers(),
        /** @var array<string, TeamToRegister> round id => who is in the pair or team, where one person registers the whole one */
        public array $teams = [],
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
