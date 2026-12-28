<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Results\SkillShareBefore;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerSkillCalculator;
use SpeedPuzzling\Web\Value\MspRatingTimeline;

/**
 * The two numbers of the skill tier under the profile's tabs that are not on the profile row (docs/features/player-header.md
 * "What it costs"). Whether the viewer may see them decides SkillTierStanding - before asking here.
 */
readonly final class GetSkillTierProgress
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * How many puzzles count toward the first tier, up to as many as it needs: the number of
     * GetPlayerBaselineProgress::solveProgress() for this one piece count, asked with every own profile without a tier - so it
     * stops counting a puzzle's solvers and the puzzles as soon as there are enough
     */
    public function countingPuzzles(string $playerId): int
    {
        $count = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(*)
FROM (
    SELECT 1
    FROM (
        SELECT DISTINCT solved.puzzle_id
        FROM puzzle_solving_time solved
        INNER JOIN puzzle ON puzzle.id = solved.puzzle_id
        INNER JOIN puzzle_difficulty ON puzzle_difficulty.puzzle_id = solved.puzzle_id
        WHERE solved.player_id = :playerId
            AND solved.puzzling_type = 'solo'
            AND solved.suspicious = false
            AND solved.seconds_to_solve IS NOT NULL
            AND puzzle.pieces_count = :piecesCount
            AND puzzle_difficulty.difficulty_score IS NOT NULL
            AND puzzle_difficulty.confidence <> 'insufficient'
    ) mine
    WHERE (
        SELECT COUNT(*)
        FROM (
            SELECT 1
            FROM puzzle_solving_time first_try
            WHERE first_try.puzzle_id = mine.puzzle_id
                AND first_try.first_attempt = true
                AND first_try.puzzling_type = 'solo'
                AND first_try.suspicious = false
                AND first_try.seconds_to_solve IS NOT NULL
            LIMIT :minSolvers
        ) enough_solvers
    ) >= :minSolvers
    LIMIT :needed
) counting
SQL,
            [
                'playerId' => $playerId,
                'piecesCount' => PlayerHeader::TIER_PIECES_COUNT,
                'minSolvers' => PlayerSkillCalculator::MIN_SOLVERS_PER_PUZZLE,
                'needed' => PlayerSkillCalculator::MINIMUM_QUALIFYING_PUZZLES,
            ],
        );
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }

    /**
     * The share on the day the place's arrow compares with as well (MspRatingTimeline), or on the last stored day not much
     * before it. Null for somebody who had no tier then
     */
    public function shareAWeekAgo(string $playerId, DateTimeImmutable $now): null|SkillShareBefore
    {
        $day = MspRatingTimeline::moveReferenceDay($now, GetPlayerRatingRanking::MOVE_DAYS);

        if ($day === null) {
            return null;
        }

        /** @var false|array{skill_percentile: float|string, snapshot_date: string} $row */
        $row = $this->database->fetchAssociative(
            'SELECT skill_percentile, snapshot_date
            FROM player_rating_snapshot
            WHERE player_id = :playerId
                AND pieces_count = :piecesCount
                AND snapshot_date <= CAST(:day AS timestamp)
                AND snapshot_date >= CAST(:notBefore AS timestamp)
                AND skill_percentile IS NOT NULL
            ORDER BY snapshot_date DESC
            LIMIT 1',
            [
                'playerId' => $playerId,
                'piecesCount' => PlayerHeader::TIER_PIECES_COUNT,
                'day' => $day->format('Y-m-d'),
                'notBefore' => MspRatingTimeline::moveNotBefore($day, GetPlayerRatingRanking::MOVE_DAYS)->format('Y-m-d'),
            ],
        );

        return $row === false ? null : new SkillShareBefore(new DateTimeImmutable($row['snapshot_date']), (float) $row['skill_percentile']);
    }
}
