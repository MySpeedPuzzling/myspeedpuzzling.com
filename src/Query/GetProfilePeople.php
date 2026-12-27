<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ProfilePeople;
use SpeedPuzzling\Web\Services\HiddenPlayers;

/**
 * The numbers beside "Pairs & teams" and "People you follow" on the own profile: as many as those pages list
 * (GetCoPuzzlers::forPlayer(), GetFavoritePlayers::forPlayerId() - ProfilePeopleTest compares them). Only the owner has the
 * pages, so nobody else's profile asks.
 */
readonly final class GetProfilePeople
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    public function ofOwner(string $playerId): ProfilePeople
    {
        $memberNotHidden = $this->hiddenPlayers->sqlExclude('hidden_member.player_id');
        $noHiddenMember = $memberNotHidden === ''
            ? ''
            : " AND NOT EXISTS (SELECT 1 FROM puzzling_team_member hidden_member WHERE hidden_member.team_id = team.id AND NOT (TRUE{$memberNotHidden}))";
        $followedNotHidden = $this->hiddenPlayers->sqlExclude('followed.id');

        /** @var array{pairs: int, teams: int, followed: int} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    COUNT(*) FILTER (WHERE team.size = 2) AS pairs,
    COUNT(*) FILTER (WHERE team.size <> 2) AS teams,
    (
        SELECT COUNT(*)
        FROM player owner
        CROSS JOIN LATERAL json_array_elements_text(owner.favorite_players::json) AS favorite(player_id)
        INNER JOIN player followed ON followed.id = favorite.player_id::uuid
        WHERE owner.id = :playerId{$followedNotHidden}
    ) AS followed
FROM puzzling_team_member me
INNER JOIN puzzling_team team ON team.id = me.team_id
WHERE me.player_id = :playerId
    AND (
        team.name IS NOT NULL
        OR team.prepared_by_id IS NOT NULL
        OR EXISTS (SELECT 1 FROM puzzle_solving_time WHERE puzzle_solving_time.puzzling_team_id = team.id)
    )
    {$noHiddenMember}
SQL, ['playerId' => $playerId]);

        return new ProfilePeople($row['pairs'], $row['teams'], $row['followed']);
    }
}
