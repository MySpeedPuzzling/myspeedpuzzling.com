<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Results\MyNumbers;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\Native\NativeWidgetPersonal;

/**
 * The numbers on the player's own card of the page "Me", in one statement and read fresh: the page is what a player comes
 * back to after adding a result.
 *
 * They are the tile "Puzzles solved" of the player's own Statistics page and of the apps' widget
 * (PlayerStatisticsReportBuilder): alone, in a pair and in a team, never a result that waits for its check, never an
 * unfinished one. GetMyNumbersTest holds them together. The month is the player's own (their time zone).
 *
 * A result known only to its month counts in that month, one known only to its year in no month, but in its year
 * (docs/features/data-import/date-precision.md "Counting"; as countSolvesPerMonth() and the month recap).
 */
readonly final class GetMyNumbers
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @return null|MyNumbers Null for a player without a solve: no numbers, no row of zeros
     */
    public function of(PlayerProfile $player): null|MyNumbers
    {
        $now = $this->clock->now()->setTimezone(NativeWidgetPersonal::zone($player->timezone));
        $month = $now->modify('first day of this month');
        $year = (int) $now->format('Y');
        $countsAsSolve = CountsAsSolve::condition('pst');
        $notHiddenSolo = $this->hiddenPlayers->sqlExclude('pst.player_id');
        $notHiddenTeam = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        // Two branches, as GetPlayerSolvedPuzzles::countSolvesPerMonth(): each reads the player's own rows by its index
        // (player_id, the team GIN)
        /** @var array{solved: int, this_month: int, this_year: int, last_year: int, rating: null|float|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    COUNT(*) AS solved,
    COUNT(*) FILTER (
        WHERE own.finished_at >= :month AND own.finished_at < :nextMonth
            AND own.finished_at_precision IS DISTINCT FROM 'year'
    ) AS this_month,
    COUNT(*) FILTER (WHERE own.finished_at >= :year AND own.finished_at < :nextYear) AS this_year,
    COUNT(*) FILTER (WHERE own.finished_at >= :lastYear AND own.finished_at < :year) AS last_year,
    (SELECT elo_rating FROM player_elo WHERE player_id = :playerId AND pieces_count = :ratedPieces) AS rating
FROM (
    SELECT pst.finished_at, pst.finished_at_precision
    FROM puzzle_solving_time pst
    WHERE pst.player_id = :playerId
        AND pst.puzzling_type = 'solo'
        AND pst.suspicious = false
        AND {$countsAsSolve}
        {$notHiddenSolo}
    UNION ALL
    SELECT pst.finished_at, pst.finished_at_precision
    FROM puzzle_solving_time pst
    WHERE pst.team IS NOT NULL
        AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND pst.puzzling_type IN ('duo', 'team')
        AND pst.suspicious = false
        AND {$countsAsSolve}
        {$notHiddenTeam}
) own
SQL, [
            'playerId' => $player->playerId,
            'ratedPieces' => PlayerHeader::TIER_PIECES_COUNT,
            'month' => $month->format('Y-m-d'),
            'nextMonth' => $month->modify('+1 month')->format('Y-m-d'),
            'year' => sprintf('%d-01-01', $year),
            'nextYear' => sprintf('%d-01-01', $year + 1),
            'lastYear' => sprintf('%d-01-01', $year - 1),
        ]);

        if ($row['solved'] === 0) {
            return null;
        }

        return new MyNumbers(
            solved: $row['solved'],
            thisMonth: $row['this_month'],
            thisYear: $row['this_year'],
            lastYear: $row['last_year'],
            rating: $row['rating'] === null || $player->rankingOptedOut ? null : (int) round((float) $row['rating'] * 1000),
            isJanuary: $now->format('n') === '1',
        );
    }
}
