<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Results\PlayerMonth;
use SpeedPuzzling\Web\Results\PlayerMonthPicture;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PlayersToday;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * "My months" of the own profile (docs/features/my-months.md): the newest months with a solve, how many solves each has
 * and a few of their pictures.
 *
 * The number equals the rows the Calendar lists under that month: latest() counts in SQL what isListed() lets through of
 * GetPlayerSolvedPuzzles::soloByPlayerId() / groupByPlayerId(). Change both or none (GetPlayerMonthsTest holds them together).
 */
readonly final class GetPlayerMonths
{
    public const int MONTHS = 3;

    public const int PICTURES = 3;

    /** The Calendar's first year (ActivityCalendarController) */
    private const string FIRST_DAY = '2015-01-01';

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PlayersToday $playersToday,
    ) {
    }

    /**
     * Whether a result of the player's lists is one of its month's solves: never one that needs verification, never an
     * unfinished one (CountsAsSolve), never one known to its year only - that one stands on 1 January and is in no month.
     */
    public static function isListed(SolvedPuzzle $result): bool
    {
        return $result->suspicious === false
            && $result->isSolve()
            && $result->datePrecision !== DatePrecision::Year;
    }

    /**
     * @return list<PlayerMonth> The newest first; nothing for a player whose only solve this is - one solve is no history
     * @throws PlayerNotFound
     */
    public function latest(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $countsAsSolve = CountsAsSolve::condition('pst');
        $notHiddenSolo = $this->hiddenPlayers->sqlExclude('pst.player_id');
        $notHiddenTeam = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        // Two branches, as countSolvesPerMonth(): each reads the player's own rows by its index (player_id, the team GIN)
        $query = <<<SQL
WITH own AS MATERIALIZED (
    SELECT pst.puzzle_id, pst.finished_at, date_trunc('month', pst.finished_at) AS month
    FROM puzzle_solving_time pst
    WHERE pst.player_id = :playerId
        AND pst.puzzling_type = 'solo'
        AND pst.finished_at >= :from
        AND pst.finished_at < :until
        AND pst.finished_at_precision IS DISTINCT FROM 'year'
        AND pst.suspicious = false
        AND {$countsAsSolve}
        {$notHiddenSolo}
    UNION ALL
    SELECT pst.puzzle_id, pst.finished_at, date_trunc('month', pst.finished_at) AS month
    FROM puzzle_solving_time pst
    WHERE pst.team IS NOT NULL
        AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND pst.puzzling_type IN ('duo', 'team')
        AND pst.finished_at >= :from
        AND pst.finished_at < :until
        AND pst.finished_at_precision IS DISTINCT FROM 'year'
        AND pst.suspicious = false
        AND {$countsAsSolve}
        {$notHiddenTeam}
), newest AS (
    SELECT month, COUNT(*) AS solves
    FROM own
    GROUP BY month
    ORDER BY month DESC
    LIMIT :months
)
SELECT to_char(newest.month, 'YYYY-MM') AS month, newest.solves, picture.image, picture.image_ratio
FROM newest
LEFT JOIN LATERAL (
    -- Each puzzle once, the last solved first; a picture still kept secret is left out
    SELECT puzzle.image, puzzle.image_ratio, MAX(own.finished_at) AS solved_at, puzzle.id
    FROM own
    INNER JOIN puzzle ON puzzle.id = own.puzzle_id
    WHERE own.month = newest.month
        AND puzzle.image IS NOT NULL
        AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= CAST(:now AS timestamp))
    GROUP BY puzzle.id
    ORDER BY solved_at DESC, puzzle.id DESC
    LIMIT :pictures
) picture ON true
ORDER BY newest.month DESC, picture.solved_at DESC, picture.id DESC
SQL;

        $now = $this->clock->now();

        /** @var list<array{month: string, solves: int|string, image: null|string, image_ratio: null|float|string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => $playerId,
            'from' => self::FIRST_DAY,
            // The Calendar opens no month to come - the player's own month, which may have begun before UTC's
            'until' => $this->playersToday->of($playerId)->modify('first day of next month')->format('Y-m-d'),
            'now' => $now->format('Y-m-d H:i:s'),
            'months' => self::MONTHS,
            'pictures' => self::PICTURES,
        ])->fetchAllAssociative();

        /** @var array<string, int> $solves */
        $solves = [];
        /** @var array<string, list<PlayerMonthPicture>> $pictures */
        $pictures = [];

        foreach ($rows as $row) {
            $solves[$row['month']] = (int) $row['solves'];
            $pictures[$row['month']] ??= [];

            if ($row['image'] !== null) {
                $pictures[$row['month']][] = new PlayerMonthPicture($row['image'], $row['image_ratio'] === null ? null : (float) $row['image_ratio']);
            }
        }

        if (array_sum($solves) < 2) {
            return [];
        }

        $months = [];

        foreach ($solves as $month => $count) {
            $months[] = new PlayerMonth((int) substr($month, 0, 4), (int) substr($month, 5, 2), $count, $pictures[$month]);
        }

        return $months;
    }
}
