<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineRound;

/**
 * A round that ended while the participant was still puzzling, their end not answered yet (OnlineAccess::forToken()) -
 * with the participant's own row in it, read while finding it out
 */
final readonly class OnlineRoundWithOpenEnd
{
    public function __construct(
        public OnlineRound $onlineRound,
        public CompetitionParticipantRound $memberRound,
    ) {
    }
}
