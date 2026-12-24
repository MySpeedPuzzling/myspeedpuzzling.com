<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\CoPuzzlerSuggestions;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PersonSuggestion;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Results\TeamSuggestion;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

readonly final class GetCoPuzzlers
{
    /**
     * A shared time weighs 1 today, a half after this many days, a third after twice as many… -
     * last month's partner outranks the one from thirty times three years ago, who still never
     * drops out of sight.
     */
    private const int SCORE_HALF_LIFE_DAYS = 60;

    /**
     * Whoever the player puzzled with this recently comes first, latest first - the partners of these weeks.
     * Everybody else is ordered by how often, the score only breaks ties. The picker re-sorts by the same rule
     * (copuzzler_picker_controller.js byRecentThenCount(), handed this value), in Pair mode by pairs only.
     */
    public const int RECENT_DAYS = 30;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private GetFavoritePlayers $getFavoritePlayers,
    ) {
    }

    public function forPlayer(string $playerId): CoPuzzlerSuggestions
    {
        // A pair/team a hidden player is part of is not offered at all - the times themselves stay
        // in the viewer's history (HiddenPlayers::sqlExcludeTeam), being reminded of them is another thing
        $notHidden = $this->hiddenPlayers->sqlExclude('hidden_member.player_id');
        $noHiddenMember = $notHidden === ''
            ? ''
            : " AND NOT EXISTS (SELECT 1 FROM puzzling_team_member hidden_member WHERE hidden_member.team_id = team.id AND NOT (TRUE{$notHidden}))";

        // A private co-puzzler is listed by the player code the viewer once entered, nothing more
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        // Printed "N together" (ResultsTogether); every result still decides who is offered and the order
        $resultsTogether = ResultsTogether::condition('together');
        $halfLife = self::SCORE_HALF_LIFE_DAYS;
        $recentSince = $this->clock->now()->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d H:i:s');

        $query = <<<SQL
SELECT
    team.id AS team_id,
    team.name AS team_name,
    team.size AS team_size,
    stats.times_count,
    stats.results_together,
    stats.last_together_at,
    stats.score,
    (archive.id IS NOT NULL) AS archived,
    member.member_key,
    member.player_id,
    member.guest_name,
    player.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.country END AS player_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE player.avatar END AS player_avatar,
    (member.player_id IS NOT NULL AND {$isPrivate}) AS player_hidden
FROM puzzling_team_member me
INNER JOIN puzzling_team team ON team.id = me.team_id
INNER JOIN LATERAL (
    SELECT
        COUNT(*) AS times_count,
        COUNT(*) FILTER (WHERE {$resultsTogether}) AS results_together,
        MAX(COALESCE(finished_at, tracked_at)) AS last_together_at,
        COALESCE(SUM(1.0 / (1 + GREATEST(0, EXTRACT(EPOCH FROM (CAST(:now AS TIMESTAMP) - COALESCE(finished_at, tracked_at))) / 86400.0) / {$halfLife})), 0) AS score
    FROM puzzle_solving_time together
    WHERE puzzling_team_id = team.id
) stats ON TRUE
INNER JOIN puzzling_team_member member ON member.team_id = team.id AND member.id <> me.id
LEFT JOIN puzzling_team_archive archive ON archive.team_id = team.id AND archive.player_id = me.player_id
LEFT JOIN player ON player.id = member.player_id
WHERE me.player_id = :playerId
    AND (stats.times_count > 0 OR team.name IS NOT NULL OR team.prepared_by_id IS NOT NULL)
    {$noHiddenMember}
ORDER BY
    CASE WHEN stats.last_together_at >= CAST(:recentSince AS TIMESTAMP) THEN stats.last_together_at END DESC NULLS LAST,
    stats.times_count DESC,
    stats.score DESC,
    team.id,
    member.position
SQL;

        /**
         * @var list<array{
         *     team_id: string,
         *     team_name: null|string,
         *     team_size: int,
         *     times_count: int,
         *     results_together: int,
         *     last_together_at: null|string,
         *     score: float|string,
         *     archived: bool,
         *     member_key: string,
         *     player_id: null|string,
         *     guest_name: null|string,
         *     player_code: null|string,
         *     player_name: null|string,
         *     player_country: null|string,
         *     player_avatar: null|string,
         *     player_hidden: bool,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'recentSince' => $recentSince,
        ]);

        /** @var array<string, array{name: null|string, size: int, count: int, together: int, last: null|string, score: float, archived: bool, members: list<string>, unclaimed: int}> $teams */
        $teams = [];
        /** @var array<string, array{value: string, label: string, playerId: null|string, code: null|string, country: null|string, avatar: null|string, hidden: bool, count: int, pairCount: int, together: int, pairTogether: int, last: null|string, pairLast: null|string, score: float, pairScore: float}> $people */
        $people = [];

        foreach ($rows as $row) {
            $teamId = $row['team_id'];
            $score = (float) $row['score'];
            $key = $row['member_key'];

            $teams[$teamId] ??= [
                'name' => $row['team_name'],
                'size' => $row['team_size'],
                'count' => $row['times_count'],
                'together' => $row['results_together'],
                'last' => $row['last_together_at'],
                'score' => $score,
                'archived' => $row['archived'],
                'members' => [],
                'unclaimed' => 0,
            ];
            $teams[$teamId]['members'][] = $key;

            $label = PlayerDisplayName::orNull($row['player_name'], $row['player_code']) ?? (string) $row['guest_name'];

            // Somebody of an imported event team nobody has claimed yet (docs/features/event-results-import/README.md
            // "Anonymous slots"): no name, no code - nobody to pick, rename or link. The team counts them
            if (trim($label) === '') {
                $teams[$teamId]['unclaimed']++;

                continue;
            }

            $people[$key] ??= [
                'value' => $row['player_code'] !== null ? '#' . strtoupper($row['player_code']) : (string) $row['guest_name'],
                'label' => $label,
                'playerId' => $row['player_id'],
                'code' => $row['player_code'] !== null ? strtoupper($row['player_code']) : null,
                'country' => $row['player_country'],
                'avatar' => $row['player_avatar'],
                'hidden' => $row['player_hidden'],
                'count' => 0,
                'pairCount' => 0,
                'together' => 0,
                'pairTogether' => 0,
                'last' => null,
                'pairLast' => null,
                'score' => 0.0,
                'pairScore' => 0.0,
            ];

            $people[$key]['count'] += $row['times_count'];
            $people[$key]['together'] += $row['results_together'];
            $people[$key]['score'] += $score;
            $people[$key]['last'] = max($people[$key]['last'], $row['last_together_at']);

            if ($row['team_size'] === 2) {
                $people[$key]['pairCount'] += $row['times_count'];
                $people[$key]['pairTogether'] += $row['results_together'];
                $people[$key]['pairScore'] += $score;
                $people[$key]['pairLast'] = max($people[$key]['pairLast'], $row['last_together_at']);
            }
        }

        $favoriteIds = [];

        foreach ($this->getFavoritePlayers->forPlayerId($playerId) as $favorite) {
            $favoriteIds[$favorite->playerId] = true;

            // The member key of a player is their id
            $people[$favorite->playerId] ??= [
                'value' => '#' . strtoupper($favorite->playerCode),
                'label' => PlayerDisplayName::of($favorite->playerName, $favorite->playerCode),
                'playerId' => $favorite->playerId,
                'code' => strtoupper($favorite->playerCode),
                'country' => $favorite->playerCountry?->name,
                'avatar' => $favorite->playerAvatar,
                'hidden' => $favorite->isPrivate,
                'count' => 0,
                'pairCount' => 0,
                'together' => 0,
                'pairTogether' => 0,
                'last' => null,
                'pairLast' => null,
                'score' => 0.0,
                'pairScore' => 0.0,
            ];
        }

        // Same rule as the teams above
        $recent = static function (array $person) use ($recentSince): string {
            $last = $person['last'];

            return is_string($last) && $last >= $recentSince ? $last : '';
        };
        uasort($people, static fn(array $a, array $b): int => [$recent($b), $b['count'], $b['score']] <=> [$recent($a), $a['count'], $a['score']]);

        $teamSuggestions = [];

        foreach ($teams as $teamId => $team) {
            $teamSuggestions[] = new TeamSuggestion(
                teamId: $teamId,
                name: $team['name'],
                size: $team['size'],
                timesCount: $team['count'],
                resultsTogether: $team['together'],
                lastTogetherAt: $team['last'] !== null ? new DateTimeImmutable($team['last']) : null,
                score: $team['score'],
                memberKeys: $team['members'],
                archived: $team['archived'],
                unclaimedCount: $team['unclaimed'],
            );
        }

        $personSuggestions = [];

        foreach ($people as $key => $person) {
            $personSuggestions[] = new PersonSuggestion(
                key: $key,
                value: $person['value'],
                label: $person['label'],
                playerId: $person['playerId'],
                playerCode: $person['code'],
                country: CountryCode::fromCode($person['country']),
                avatar: $person['avatar'],
                timesCount: $person['count'],
                pairTimesCount: $person['pairCount'],
                resultsTogether: $person['together'],
                pairResultsTogether: $person['pairTogether'],
                lastTogetherAt: $person['last'] !== null ? new DateTimeImmutable($person['last']) : null,
                pairLastTogetherAt: $person['pairLast'] !== null ? new DateTimeImmutable($person['pairLast']) : null,
                score: $person['score'],
                pairScore: $person['pairScore'],
                isFavorite: $person['playerId'] !== null && isset($favoriteIds[$person['playerId']]),
                isHidden: $person['hidden'],
            );
        }

        return new CoPuzzlerSuggestions($teamSuggestions, $personSuggestions);
    }

    /**
     * The player's favourite puzzlers in the add form's order (the site search's empty state, docs/features/site-search.md):
     * the ones they puzzled with in the last RECENT_DAYS days first, latest first, then by how often they puzzled
     * together (the score breaks ties) - forPlayer()'s rule, counted over the same pairs and teams (a team with a
     * hidden member counts for nobody). Favourites they never puzzled with follow, the latest active first (the
     * community stats' last result), then by name. Blocked players never; a private one the viewer may not see by
     * code only, and their own activity is not read - they follow the others by code, as on the favourites page.
     *
     * @return list<PlayerIdentification>
     */
    public function favoritesInPickerOrder(string $playerId, int $limit): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('fav.id');
        $memberNotHidden = $this->hiddenPlayers->sqlExclude('hidden_member.player_id');
        $noHiddenMember = $memberNotHidden === ''
            ? ''
            : " AND NOT EXISTS (SELECT 1 FROM puzzling_team_member hidden_member WHERE hidden_member.team_id = me.team_id AND NOT (TRUE{$memberNotHidden}))";
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('fav');
        $halfLife = self::SCORE_HALF_LIFE_DAYS;

        $query = <<<SQL
SELECT
    fav.id AS player_id,
    CASE WHEN {$isPrivate} THEN NULL ELSE fav.name END AS player_name,
    fav.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE fav.country END AS player_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE fav.avatar END AS player_avatar,
    {$isPrivate} AS is_private
FROM player viewer
CROSS JOIN LATERAL json_array_elements_text(viewer.favorite_players::json) AS fav_player_id
INNER JOIN player fav ON fav.id = fav_player_id::uuid
LEFT JOIN LATERAL (
    SELECT
        COUNT(*) AS times_count,
        MAX(COALESCE(shared.finished_at, shared.tracked_at)) AS last_together_at,
        COALESCE(SUM(1.0 / (1 + GREATEST(0, EXTRACT(EPOCH FROM (CAST(:now AS TIMESTAMP) - COALESCE(shared.finished_at, shared.tracked_at))) / 86400.0) / {$halfLife})), 0) AS score
    FROM puzzling_team_member me
    INNER JOIN puzzling_team_member them ON them.team_id = me.team_id AND them.player_id = fav.id
    INNER JOIN puzzle_solving_time shared ON shared.puzzling_team_id = me.team_id
    WHERE me.player_id = viewer.id
        {$noHiddenMember}
) together ON TRUE
LEFT JOIN community_player_stats activity ON activity.player_id = fav.id AND NOT {$isPrivate}
WHERE viewer.id = :playerId{$notHidden}
ORDER BY
    CASE WHEN together.last_together_at >= CAST(:recentSince AS TIMESTAMP) THEN together.last_together_at END DESC NULLS LAST,
    together.times_count DESC,
    together.score DESC,
    activity.last_solved_at DESC NULLS LAST,
    {$isPrivate},
    CASE WHEN {$isPrivate} THEN NULL ELSE LOWER(fav.name) END NULLS LAST,
    fav.code
LIMIT :limit
SQL;

        /**
         * @var list<array{
         *     player_id: string,
         *     player_code: string,
         *     player_name: null|string,
         *     player_country: null|string,
         *     player_avatar: null|string,
         *     is_private: bool,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'recentSince' => $this->clock->now()->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d H:i:s'),
            'limit' => max(1, $limit),
        ]);

        return array_map(PlayerIdentification::fromDatabaseRow(...), $rows);
    }
}
