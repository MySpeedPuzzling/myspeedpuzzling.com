<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\AskedTeammate;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * "Ann registered you for their team" (docs/features/competitions-management/registration.md "One person registers the whole
 * pair or team"): places of rounds ahead that wait for somebody picked from the suggestions. Never across a block, either way,
 * never for an event that is not public, and once for a round and a captain, whatever happens to the place later.
 */
readonly final class GetAskedTeammates
{
    public function __construct(
        private Connection $database,
        private GetRegistrationRounds $getRegistrationRounds,
    ) {
    }

    /**
     * @return list<AskedTeammate>
     */
    public function untold(string $competitionId): array
    {
        $isPublic = IsCompetitionPubliclyVisible::SQL_CONDITION;
        /** @var list<array{player_id: string, captain_id: string, captain_player_id: string, round_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT
    place.asked_player_id AS player_id,
    captain.id AS captain_id,
    captain.player_id AS captain_player_id,
    round.id AS round_id
FROM competition_round round
INNER JOIN competition c ON c.id = round.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_team_registration registration ON registration.round_id = round.id AND registration.team_id IS NOT NULL
INNER JOIN competition_team_place place ON place.registration_id = registration.id
INNER JOIN competition_participant written ON written.id = place.participant_id AND written.player_id IS NULL AND written.deleted_at IS NULL
INNER JOIN competition_participant captain ON captain.id = registration.captain_id AND captain.deleted_at IS NULL AND captain.player_id IS NOT NULL
WHERE c.id = :competitionId
    AND round.registers_whole_teams
    AND {$isPublic}
    AND place.asked_player_id IS NOT NULL
    AND place.asked_player_id <> captain.player_id
    AND NOT EXISTS (
        SELECT 1
        FROM notification told
        WHERE told.player_id = place.asked_player_id
            AND told.type = :type
            AND told.actor_player_id = captain.player_id
            AND told.target_competition_round_id = round.id
    )
    AND NOT EXISTS (
        SELECT 1 FROM user_block between_them
        WHERE (between_them.blocker_id = place.asked_player_id AND between_them.blocked_id = captain.player_id)
            OR (between_them.blocker_id = captain.player_id AND between_them.blocked_id = place.asked_player_id)
    )
ORDER BY round.id, captain.id, place.asked_player_id
SQL,
            ['competitionId' => $competitionId, 'type' => NotificationType::NamedAsTeammate->value],
        );

        if ($rows === []) {
            return [];
        }

        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);

        return array_values(array_map(
            static fn (array $row): AskedTeammate => new AskedTeammate($row['player_id'], $row['captain_id'], $row['captain_player_id'], $row['round_id']),
            array_filter($rows, static fn (array $row): bool => ($rounds[$row['round_id']] ?? null)?->isAhead === true),
        ));
    }
}
