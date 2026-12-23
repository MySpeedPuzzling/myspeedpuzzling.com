<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueManagerRounds;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The rounds a league manager (LeagueManager) may enter results of, read from the league as it is now: a round taken out
 * of the league, or the person removed, is gone from the next request on (docs/features/leagues/managers.md).
 *
 * Only rounds of events under the league's home: whoever adds a manager can edit those events themselves, while a round of
 * an event from elsewhere got into the league by its own organiser, who never agreed to a stranger entering its results.
 *
 * One statement per request, none for a player who manages no league (GetCompetitionPermissions says so already).
 */
final class GetLeagueManagerRounds implements ResetInterface
{
    /** @var array<string, LeagueManagerRounds> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $database,
        private readonly GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    public function forPlayer(string $playerId): LeagueManagerRounds
    {
        $playerId = strtolower($playerId);

        return $this->cache[$playerId] ??= $this->read($playerId);
    }

    private function read(string $playerId): LeagueManagerRounds
    {
        if ($this->getCompetitionPermissions->forPlayer($playerId)->managedLeagueIds() === []) {
            return new LeagueManagerRounds();
        }

        /** @var list<array{league_id: string, round_id: string, competition_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT DISTINCT l.id::text AS league_id, cr.id::text AS round_id, c.id::text AS competition_id
FROM league_manager lm
INNER JOIN league l ON l.id = lm.league_id AND l.kind = 'season'
INNER JOIN league_week lw ON lw.league_id = l.id
INNER JOIN league_week_round lwr ON lwr.week_id = lw.id
INNER JOIN competition_round cr ON cr.id = lwr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE lm.player_id = :playerId
    AND (c.series_id = l.series_id OR COALESCE(c.organization_id, cs.organization_id) = l.organization_id)
SQL, ['playerId' => $playerId]);

        $rounds = [];

        foreach ($rows as $row) {
            $rounds[$row['league_id']][$row['round_id']] = $row['competition_id'];
        }

        return new LeagueManagerRounds($rounds);
    }
}
