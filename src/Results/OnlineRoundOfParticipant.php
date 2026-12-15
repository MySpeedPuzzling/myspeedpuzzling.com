<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineRound;

/**
 * A round the participant is entered in, with their own row in it - read while choosing the round their page is about
 * (OnlineAccess::forToken()): a live round of theirs, or one that ended with their end not answered yet
 */
final readonly class OnlineRoundOfParticipant
{
    public function __construct(
        public OnlineRound $onlineRound,
        public CompetitionParticipantRound $memberRound,
    ) {
    }
}
