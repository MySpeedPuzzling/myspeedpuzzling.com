<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Results\PlayerCard;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;

/**
 * The player card's numbers in one statement (docs/features/players-page/README.md): the precomputed
 * community_player_stats row, the skill tier on 500 pieces, and two counts with a page behind them. The card's
 * controller resolves the player through GetPlayerProfile::byId() first; the blocklist fragment here is a second lock on
 * the same door.
 *
 * - "Puzzles you've both solved" is the number of puzzles the comparison of the two lists (GetComparisonResults, solo,
 *   everything else at its default) - keep the conditions the same.
 * - "For sale or swap" is every row of the player's sell/swap list, reserved ones too, as that page shows it; none for a
 *   seller banned from the marketplace.
 */
readonly final class GetPlayerCard
{
    // The piece count of the skill tier on the card - the same as the player header's tier
    public const int PIECES_COUNT = 500;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $withActivity the 12-month strip is members-only: anyone else does not even load it
     * @param null|string $viewerId the signed-in player looking at somebody else's card - without one the puzzles both
     *                              have solved are not counted
     *
     * @throws PlayerNotFound
     */
    public function byPlayerId(string $playerId, bool $withActivity, null|string $viewerId = null): PlayerCard
    {
        $notHidden = $this->hiddenPlayers->sqlExclude('p.id');
        // As the page it leads to counts them for this viewer
        $offerShown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'ssi.puzzle_id');
        $monthlySolves = $withActivity ? 's.monthly_solves' : 'NULL';
        $bothSolved = '0';
        $parameters = [
            'playerId' => $playerId,
            'piecesCount' => self::PIECES_COUNT,
        ];

        if ($viewerId !== null && $viewerId !== $playerId) {
            $bothSolved = <<<SQL
(
        SELECT COUNT(DISTINCT pst.puzzle_id)
        FROM puzzle_solving_time pst
        INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
        WHERE pst.player_id = p.id
            AND pst.player_id IS NOT NULL
            AND pst.puzzling_type = 'solo'
            AND pst.suspicious = false
            AND pst.seconds_to_solve IS NOT NULL
            AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS TIMESTAMP))
            AND EXISTS (
                SELECT 1
                FROM puzzle_solving_time mine
                WHERE mine.player_id = :viewerId
                    AND mine.puzzle_id = pst.puzzle_id
                    AND mine.puzzling_type = 'solo'
                    AND mine.suspicious = false
                    AND mine.seconds_to_solve IS NOT NULL
            )
    )
SQL;
            $parameters['viewerId'] = $viewerId;
            $parameters['now'] = $this->clock->now()->format('Y-m-d H:i:s');
        }

        // A player registered since the last cron run has no stats row yet: zeros. The tier is left out for a player who
        // opted out of rankings.
        $query = <<<SQL
SELECT
    COALESCE(s.solved_total, 0) AS solved_total,
    COALESCE(s.pieces_total, 0) AS pieces_total,
    s.best500_seconds,
    s.best1000_seconds,
    s.last_solved_at,
    {$monthlySolves} AS monthly_solves,
    p.ranking_opted_out,
    CASE WHEN p.ranking_opted_out THEN NULL ELSE skill.skill_tier END AS skill_tier,
    {$bothSolved} AS both_solved,
    CASE WHEN p.marketplace_banned THEN 0 ELSE (
        SELECT COUNT(*) FROM sell_swap_list_item ssi WHERE ssi.player_id = p.id{$offerShown}
    ) END AS for_sale
FROM player p
LEFT JOIN community_player_stats s ON s.player_id = p.id
LEFT JOIN player_skill skill ON skill.player_id = p.id AND skill.pieces_count = :piecesCount
WHERE p.id = :playerId
    {$notHidden}
SQL;

        $row = $this->database
            ->executeQuery($query, $parameters)
            ->fetchAssociative();

        if ($row === false) {
            throw new PlayerNotFound();
        }

        /**
         * @var array{
         *     solved_total: int|string,
         *     pieces_total: int|string,
         *     best500_seconds: null|int|string,
         *     best1000_seconds: null|int|string,
         *     last_solved_at: null|string,
         *     monthly_solves: null|string,
         *     ranking_opted_out: bool,
         *     skill_tier: null|int|string,
         *     both_solved: int|string,
         *     for_sale: int|string,
         * } $row
         */
        return PlayerCard::fromDatabaseRow($row);
    }
}
