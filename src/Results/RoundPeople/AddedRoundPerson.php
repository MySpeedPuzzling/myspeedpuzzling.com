<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\RoundPeople;

/**
 * One person added (or, on a dry run, to be added) to a pair/team of another round - RoundPeopleOfRound.
 */
readonly final class AddedRoundPerson
{
    public function __construct(
        public string $participantId,
        public string $name,
        // The pair/team of the round the people are copied from
        public string $sourceTeamId,
        public string $teamId,
        // As the organiser knows the pair/team there: its name, else its people
        public string $teamLabel,
        // SheetChange::OUT or SheetChange::IN (in that round without a pair/team) - the `from` of the change
        public string $from,
        // The pair/team has a result there already: it stays as it is and is this person's too from now on
        public bool $teamHasResult,
    ) {
    }
}
