<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\TeamPlaceToTake;

/**
 * The places in pairs and teams somebody was written down for and has not taken yet (docs/features/competitions-management/
 * registration.md "One person registers the whole pair or team"): for whoever holds the personal link, and the way there from the bell
 */
readonly final class GetTeamPlacesToTake
{
    public function __construct(
        private Connection $database,
        private GetRegistrationRounds $getRegistrationRounds,
    ) {
    }

    /**
     * @return list<TeamPlaceToTake> of rounds that are ahead, the first one first
     */
    public function ofParticipant(string $competitionId, string $participantId): array
    {
        /** @var list<array{round_id: string, team_name: null|string, captain_name: null|string, others: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    registration.round_id,
    team.name AS team_name,
    captain.name AS captain_name,
    (
        SELECT json_agg(mate.name ORDER BY mate.id IS NOT DISTINCT FROM registration.captain_id DESC, other.id)
        FROM competition_participant_round other
        INNER JOIN competition_participant mate ON mate.id = other.participant_id AND mate.deleted_at IS NULL
        WHERE other.team_id = team.id AND mate.id <> person.id
    ) AS others
FROM competition_team_place place
INNER JOIN competition_participant person ON person.id = place.participant_id AND person.player_id IS NULL AND person.deleted_at IS NULL
INNER JOIN competition_team_registration registration ON registration.id = place.registration_id
INNER JOIN competition_team team ON team.id = registration.team_id
INNER JOIN competition_participant_round entry ON entry.participant_id = person.id AND entry.team_id = team.id
LEFT JOIN competition_participant captain ON captain.id = registration.captain_id AND captain.deleted_at IS NULL
WHERE place.participant_id = :participantId
SQL,
            ['participantId' => $participantId],
        );

        if ($rows === []) {
            return [];
        }

        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        $places = [];

        foreach ($rows as $row) {
            $round = $rounds[$row['round_id']] ?? null;

            if ($round === null || $round->isAhead === false) {
                continue;
            }

            /** @var list<string> $others */
            $others = json_decode($row['others'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $places[] = new TeamPlaceToTake($round, $row['team_name'], $row['captain_name'], $others);
        }

        usort($places, static fn (TeamPlaceToTake $one, TeamPlaceToTake $other): int => $one->round->startsAt <=> $other->round->startsAt);

        return $places;
    }

    /**
     * The link of the place the player was picked for in this round, while nobody has taken it - like the line in the bell never
     * across a block, either way
     */
    public function linkOfAsked(string $competitionId, string $roundId, string $playerId): null|string
    {
        $token = $this->database->fetchOne(
            <<<SQL
SELECT person.claim_token
FROM competition_team_place place
INNER JOIN competition_participant person ON person.id = place.participant_id AND person.player_id IS NULL AND person.deleted_at IS NULL AND person.claim_token IS NOT NULL
INNER JOIN competition_team_registration registration ON registration.id = place.registration_id AND registration.round_id = :roundId
INNER JOIN competition_participant_round entry ON entry.participant_id = person.id AND entry.team_id = registration.team_id
LEFT JOIN competition_participant captain ON captain.id = registration.captain_id
WHERE place.asked_player_id = :playerId AND person.competition_id = :competitionId
    AND NOT EXISTS (
        SELECT 1 FROM user_block between_them
        WHERE (between_them.blocker_id = place.asked_player_id AND between_them.blocked_id = captain.player_id)
            OR (between_them.blocker_id = captain.player_id AND between_them.blocked_id = place.asked_player_id)
    )
ORDER BY place.id DESC
LIMIT 1
SQL,
            ['competitionId' => $competitionId, 'roundId' => $roundId, 'playerId' => $playerId],
        );

        return is_string($token) ? $token : null;
    }
}
