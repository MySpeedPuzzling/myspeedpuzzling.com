<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * An official result a person removed (RecordRoundResultsHandler) - for OnlineHostResultTakenBack
 */
readonly final class OnlineRemovedResult
{
    public function __construct(
        public CompetitionParticipantRound|CompetitionTeam $entry,
        public RoundEntryResult $result,
        // false = recorded by the online automatic confirmation
        public bool $enteredByPerson,
    ) {
    }
}
