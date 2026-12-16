<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\MonthRecap;
use SpeedPuzzling\Web\Results\MonthRecapSolve;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;

/**
 * A player's month for the month recap (docs/features/month-recap.md "What is counted"), for the player alone. What counts
 * is Puzzled's rule (YearRecapPersonResults), the same as GetPlayerMonthSoFar: own results and every pair or team they were
 * in, never a suspicious time or a secret puzzle; an unfinished result adds its pieces and time but is no solve; a result
 * known only to its year is in no month. An official (imported) result is a solve, its time is never the player's.
 */
readonly final class GetPlayerMonthRecap
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(string $playerId, DateTimeImmutable $month): MonthRecap
    {
        $monthResults = self::monthResults();
        $extraPhotos = ResultPhotoPaths::sqlColumn('pst');

        // The personal best looks at the player's own earlier solo times of the same puzzle only: (puzzle_id, player_id)
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH month_results AS MATERIALIZED ({$monthResults})
SELECT
    result.is_solve,
    result.pieces_puzzled,
    CASE WHEN result.imported THEN NULL ELSE result.seconds_puzzled END AS seconds_puzzled,
    result.pieces_count,
    CASE WHEN result.imported THEN NULL ELSE result.seconds_to_solve END AS seconds,
    CASE WHEN result.exact_day THEN EXTRACT(DAY FROM result.solved_on)::int END AS day,
    (result.puzzling_type = 'solo') AS solo,
    COALESCE(result.first_attempt, false) AS first_try,
    (result.seconds_to_solve IS NULL AND NOT result.imported AND result.relay_result_id IS NULL) AS without_clock,
    COALESCE(result.puzzling_type = 'solo' AND NOT result.imported AND result.seconds_to_solve < earlier.seconds, false) AS personal_best,
    puzzle.name AS puzzle,
    result.manufacturer_id,
    manufacturer.name AS brand,
    CASE WHEN picture.held_back THEN NULL ELSE puzzle.image END AS image,
    CASE WHEN picture.held_back THEN NULL ELSE puzzle.image_ratio END AS image_ratio,
    CASE WHEN picture.held_back THEN NULL ELSE pst.finished_puzzle_photo END AS photo,
    CASE WHEN picture.held_back THEN NULL ELSE photos.extra_photos END AS extra_photos
FROM month_results AS result
INNER JOIN puzzle_solving_time pst ON pst.id = result.time_id
INNER JOIN puzzle ON puzzle.id = result.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = result.manufacturer_id
CROSS JOIN LATERAL (SELECT puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now AS held_back) AS picture
CROSS JOIN LATERAL (SELECT {$extraPhotos}) AS photos
LEFT JOIN LATERAL (
    SELECT MIN(before.seconds_to_solve) AS seconds
    FROM puzzle_solving_time before
    WHERE before.puzzle_id = result.puzzle_id
        AND before.player_id = :playerId
        AND before.puzzling_type = 'solo'
        AND before.suspicious = false
        AND before.seconds_to_solve IS NOT NULL
        AND (COALESCE(before.finished_at, before.tracked_at), before.tracked_at) < (result.solved_on, result.tracked_at)
) AS earlier ON result.puzzling_type = 'solo' AND result.seconds_to_solve IS NOT NULL
ORDER BY result.solved_on, result.tracked_at, result.time_id
SQL, $this->parameters($playerId, $month));

        $solves = [];
        $pieces = 0;
        $seconds = 0;
        $brands = [];

        /** @var array{is_solve: bool, pieces_puzzled: int, seconds_puzzled: null|int, pieces_count: int, seconds: null|int, day: null|int, solo: bool, first_try: bool, without_clock: bool, personal_best: bool, puzzle: string, manufacturer_id: null|string, brand: null|string, image: null|string, image_ratio: null|float|string, photo: null|string, extra_photos: null|string} $row */
        foreach ($rows as $row) {
            $pieces += $row['pieces_puzzled'];
            $seconds += $row['seconds_puzzled'] ?? 0;

            if ($row['is_solve'] === false) {
                continue;
            }

            if ($row['manufacturer_id'] !== null) {
                $brands[$row['manufacturer_id']] = true;
            }

            $solves[] = new MonthRecapSolve(
                puzzle: $row['puzzle'],
                brand: $row['brand'],
                pieces: $row['pieces_count'],
                seconds: $row['seconds'],
                day: $row['day'],
                solo: $row['solo'],
                firstTry: $row['first_try'],
                personalBest: $row['personal_best'],
                withoutClock: $row['without_clock'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                photos: $row['photo'] !== null ? [$row['photo'], ...ResultPhotoPaths::fromJson($row['extra_photos'])] : [],
            );
        }

        return new MonthRecap($month->modify('first day of this month')->setTime(0, 0), $solves, $pieces, $seconds, count($brands));
    }

    /**
     * Whether there is a month to show at all: at least one solve. Stops at the first one
     */
    public function hasSolve(string $playerId, DateTimeImmutable $month): bool
    {
        $monthResults = self::monthResults();

        return $this->database->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM ({$monthResults}) AS result WHERE result.is_solve)",
            $this->parameters($playerId, $month),
        ) === true;
    }

    private static function monthResults(): string
    {
        $personResults = YearRecapPersonResults::sqlOfPlayer();

        return "SELECT * FROM ({$personResults}) AS person_result WHERE person_result.finished_at_precision IS DISTINCT FROM 'year'";
    }

    /**
     * @return array{playerId: string, yearStart: string, yearEnd: string, now: string}
     */
    private function parameters(string $playerId, DateTimeImmutable $month): array
    {
        $from = $month->modify('first day of this month')->setTime(0, 0);

        return [
            'playerId' => $playerId,
            'yearStart' => $from->format('Y-m-d H:i:s'),
            'yearEnd' => $from->modify('+1 month')->format('Y-m-d H:i:s'),
            'now' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }
}
