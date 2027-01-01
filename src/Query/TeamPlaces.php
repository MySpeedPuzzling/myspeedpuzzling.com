<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\RoundRegistrationState;

/**
 * Places of pairs and teams registered as a whole that nobody has a name for (docs/features/competitions-management/
 * registration.md "One person registers the whole pair or team"). They are taken: whoever counts how full an event is adds
 * them to its people. The people themselves are counted as everybody else, and a round of teams counts teams - so only the
 * event's own limit needs these.
 */
final class TeamPlaces
{
    /**
     * Places kept for people nobody knows yet, in teams that have their places - a team nobody of is going any more keeps none
     */
    public static function sqlFree(string $competitionId): string
    {
        $going = CompetitionParticipantGoing::sql('member');

        return <<<SQL
(
    SELECT CAST(COALESCE(SUM(GREATEST(registered_team.places - members.known, 0)), 0) AS integer)
    FROM competition_team_registration registered_team
    INNER JOIN competition_round team_round ON team_round.id = registered_team.round_id
    CROSS JOIN LATERAL (
        SELECT COUNT(*) AS known
        FROM competition_participant_round member_entry
        INNER JOIN competition_participant member ON member.id = member_entry.participant_id
        WHERE member_entry.team_id = registered_team.team_id AND {$going}
    ) members
    WHERE team_round.competition_id = {$competitionId} AND members.known > 0
)
SQL;
    }

    /**
     * Places a waiting team needs besides its captain, who is counted with the people
     */
    public static function sqlAwaited(string $competitionId): string
    {
        $isWaiting = RoundRegistrationState::sqlIsWaiting('turn', 'captain');

        return <<<SQL
(
    SELECT CAST(COALESCE(SUM(waiting_team.places - 1), 0) AS integer)
    FROM competition_team_registration waiting_team
    INNER JOIN competition_round team_round ON team_round.id = waiting_team.round_id
    INNER JOIN competition_participant captain ON captain.id = waiting_team.captain_id
    INNER JOIN competition_round_registration turn ON turn.participant_id = captain.id AND turn.round_id = waiting_team.round_id
    WHERE team_round.competition_id = {$competitionId} AND waiting_team.team_id IS NULL AND {$isWaiting}
)
SQL;
    }

    /**
     * How many places of a round's own limit are taken: teams where one person registers the whole one - somebody who is in
     * none yet counts as one - and people everywhere else
     *
     * @param string $people the count of the people in it
     */
    public static function sqlTakenIn(string $round, string $people): string
    {
        $going = CompetitionParticipantGoing::sql('member');

        return <<<SQL
CASE WHEN {$round}.registers_whole_teams THEN (
    SELECT COUNT(DISTINCT COALESCE(member_entry.team_id, member_entry.id))
    FROM competition_participant_round member_entry
    INNER JOIN competition_participant member ON member.id = member_entry.participant_id
    WHERE member_entry.round_id = {$round}.id AND {$going}
) ELSE {$people} END
SQL;
    }
}
