<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * The personal links of everybody in a participant's pair/team in a round, theirs included (docs/features/
 * online-competitions/join-link.md §3.3) - the team shares one online entry, so a change of who holds it (a takeover, a
 * new captain) makes every member's cached heartbeat lookup stale (OnlineAccessLight::forget()). Empty for a solo entry,
 * a member in no team, or a round the participant is not in. One statement.
 *
 * Also the team's members' names for the participant's page (memberNames()).
 */
readonly final class GetOnlineTeamMembers
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string>
     */
    public function tokensOf(string $participantId, string $roundId): array
    {
        if (Uuid::isValid($participantId) === false || Uuid::isValid($roundId) === false) {
            return [];
        }

        /** @var list<string> $tokens */
        $tokens = $this->database->fetchFirstColumn(
            <<<SQL
SELECT cp.online_token
FROM competition_participant_round member
INNER JOIN competition_participant_round mate ON mate.team_id = member.team_id
INNER JOIN competition_participant cp ON cp.id = mate.participant_id
WHERE member.participant_id = :participantId
    AND member.round_id = :roundId
    AND member.team_id IS NOT NULL
    AND cp.online_token IS NOT NULL
SQL,
            ['participantId' => strtolower($participantId), 'roundId' => strtolower($roundId)],
        );

        return $tokens;
    }

    /**
     * The names of a pair's/team's members who are going, in the organiser's order (RoundResultEntry's: name, then id) -
     * the organiser's names only, never a linked player's profile (the participant's page has no viewer to unmask for).
     *
     * @return list<string>
     */
    public function memberNames(string $teamId): array
    {
        if (Uuid::isValid($teamId) === false) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');

        /** @var list<string> $names */
        $names = $this->database->fetchFirstColumn(
            <<<SQL
SELECT cp.name
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
WHERE cpr.team_id = :teamId
    AND {$going}
ORDER BY cp.name, cp.id
SQL,
            ['teamId' => strtolower($teamId)],
        );

        return $names;
    }
}
