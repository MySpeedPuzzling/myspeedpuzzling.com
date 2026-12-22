<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Results\RoundRemovalRegistrations;

/**
 * What deleting a round takes from the people who chose it (docs/features/competitions-management/registration.md "Per
 * round") - the organiser's page before it, by the rule of RoundRegistrations::roundIsGoing().
 */
readonly final class GetRoundRemovalRegistrations
{
    public function __construct(
        private GetRoundRegistrations $getRoundRegistrations,
    ) {
    }

    /**
     * Null: nobody registered for the round themselves and no payment of it is noted
     */
    public function of(string $competitionId, string $roundId): null|RoundRemovalRegistrations
    {
        $roundId = strtolower($roundId);
        $places = $waiting = $waitingOnlyHere = 0;
        $paidKept = $paidLost = [];
        $isAskedFor = false;

        foreach ($this->getRoundRegistrations->ofCompetition($competitionId) as $participantId => $registrants) {
            $here = array_find($registrants, static fn (RoundRegistrant $registrant): bool => $registrant->roundId === $roundId);

            if ($here === null) {
                continue;
            }

            $isAskedFor = $isAskedFor || $here->isOwnChoice || $here->isPaid();

            if ($here->isWaiting()) {
                $waiting++;
                $waitingOnlyHere += $here->isOnlyWaiting && count($registrants) === 1 ? 1 : 0;

                continue;
            }

            $places++;

            if ($here->isPaid()) {
                $hasAnotherPlace = array_any($registrants, static fn (RoundRegistrant $registrant): bool => $registrant !== $here && $registrant->isWaiting() === false);
                $hasAnotherPlace ? $paidLost[$participantId] = $here->name : $paidKept[$participantId] = $here->name;
            }
        }

        return $isAskedFor ? new RoundRemovalRegistrations($places, $waiting, $waitingOnlyHere, $paidKept, $paidLost) : null;
    }
}
