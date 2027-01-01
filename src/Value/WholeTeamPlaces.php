<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;

/**
 * A round's number of places when it starts or stops counting whole pairs or teams (docs/features/competitions-management/
 * registration.md "One person registers the whole pair or team"). It is worked out and never emptied: an empty number means
 * "no limit", so the round would be open to everybody. The page says the same at once (round_places_controller.js)
 */
final class WholeTeamPlaces
{
    public static function inTeams(null|int $people, int $teamSize): null|int
    {
        return $people === null ? null : max(1, intdiv($people, $teamSize));
    }

    public static function inPeople(null|int $teams, int $teamSize): null|int
    {
        return $teams === null ? null : min(ChangeCompetitionRegistrationSettings::CAPACITY_MAX, $teams * $teamSize);
    }
}
