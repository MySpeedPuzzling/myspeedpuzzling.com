<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Query\SolvingTimeRoundMatch;
use SpeedPuzzling\Web\Services\UnfinishedResults\RoundTimeLimitFromResult;

/**
 * Brings puzzle_solving_time.competition_round_id (+ round_chosen) in line with the one rule SolvingTimeRoundMatch,
 * for one competition, for the editions of one series or for all of them. Two set-based updates: every time with a
 * candidate round gets the rule's answer (a round, or none when the evidence does not single one out - only times
 * whose puzzle is in several rounds of their category), every time without a candidate is unlinked. An imported event
 * result with a round is left alone (SolvingTimeRoundResolver::SQL_ROUND_IS_DERIVED). Unfinished results it newly links
 * take their round's time limit, or give a round without one the limit they typed (unfinishedResultsJoinTheirRound()).
 *
 * Must only run after the changes it reacts to are flushed - from a postFlush domain event handler or a
 * console command, never from the handler that persists the change.
 */
readonly final class RoundResultsReconciler
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{linked: int, unlinked: int}
     */
    public function reconcile(null|UuidInterface $competitionId = null): array
    {
        if ($competitionId === null) {
            return $this->run('', '', []);
        }

        // A time can point at a round of another competition after its competition was changed, so the
        // competition scope includes times linked to one of this competition's rounds
        return $this->run(
            'AND pst.competition_id = :competitionId',
            'AND (pst.competition_id = :competitionId OR pst.competition_round_id IN (SELECT id FROM competition_round WHERE competition_id = :competitionId))',
            ['competitionId' => $competitionId->toString()],
        );
    }

    /**
     * The times of every edition of the series - after its series picks were re-matched (SeriesEditionReconciler): a
     * pick that left an edition, or became series-level, may still point at a round of an edition of the series.
     *
     * @return array{linked: int, unlinked: int}
     */
    public function reconcileSeries(UuidInterface $seriesId): array
    {
        return $this->run(
            'AND pst.competition_id IN (SELECT id FROM competition WHERE series_id = :seriesId)',
            'AND (
        pst.competition_id IN (SELECT id FROM competition WHERE series_id = :seriesId)
        OR pst.competition_series_id = :seriesId
        OR pst.competition_round_id IN (
            SELECT cr.id FROM competition_round cr INNER JOIN competition c ON c.id = cr.competition_id WHERE c.series_id = :seriesId
        )
    )',
            ['seriesId' => $seriesId->toString()],
        );
    }

    /**
     * @param array<string, string> $parameters
     * @return array{linked: int, unlinked: int}
     */
    private function run(string $linkScope, string $unlinkScope, array $parameters): array
    {
        // An imported event result keeps the round its import gave it - neither re-linked nor unlinked (README D10)
        $derived = SolvingTimeRoundResolver::SQL_ROUND_IS_DERIVED;
        $chosen = SolvingTimeRoundMatch::sqlChosen('pst');
        $candidates = SolvingTimeRoundMatch::sqlCandidates(<<<SQL
    SELECT pst.id AS time_id,
        pst.competition_id,
        pst.puzzle_id,
        pst.puzzling_type AS category,
        pst.competition_round_id AS current_round_id,
        {$chosen} AS chosen,
        pst.player_id AS owner_id,
        pst.team AS team_json,
        pst.seconds_to_solve AS seconds,
        pst.pieces_placed,
        CASE WHEN pst.finished_at_precision IS NULL THEN CAST(pst.finished_at AS DATE) END AS solve_day,
        pst.tracked_at,
        pst.created_via
    FROM puzzle_solving_time pst
    WHERE pst.competition_id IS NOT NULL
        AND {$derived}
        {$linkScope}
SQL);
        $answer = SolvingTimeRoundMatch::sqlAnswer();

        // Every time with a candidate round gets the rule's answer - a round, or none when the evidence does not single
        // one out; a round the player named stays chosen while it is a candidate, else the flag goes with it
        // `previous` is read from the statement's snapshot - the round each changed time had before this run
        /** @var array{linked: int|string, unlinked: int|string, newly_linked_unfinished: string} $changed */
        $changed = $this->database->fetchAssociative(
            <<<SQL
WITH {$candidates},
changed AS (
    UPDATE puzzle_solving_time AS target
    SET competition_round_id = answer.round_id,
        round_chosen = answer.chosen
    FROM ({$answer}) AS answer, puzzle_solving_time AS previous
    WHERE target.id = answer.time_id
        AND previous.id = target.id
        AND (target.competition_round_id IS DISTINCT FROM answer.round_id OR target.round_chosen IS DISTINCT FROM answer.chosen)
    RETURNING target.id AS time_id, target.competition_round_id, previous.competition_round_id AS previous_round_id, target.pieces_placed
)
SELECT COUNT(*) FILTER (WHERE competition_round_id IS NOT NULL) AS linked,
    COUNT(*) FILTER (WHERE competition_round_id IS NULL) AS unlinked,
    COALESCE(
        JSON_AGG(time_id) FILTER (WHERE pieces_placed IS NOT NULL AND competition_round_id IS NOT NULL AND competition_round_id IS DISTINCT FROM previous_round_id),
        '[]'
    ) AS newly_linked_unfinished
FROM changed
SQL,
            $parameters,
        );

        // A time without any candidate any more (its competition, puzzle or category changed, the round lost the puzzle)
        $unlinked = $this->database->executeStatement(
            <<<SQL
UPDATE puzzle_solving_time AS pst
SET competition_round_id = NULL,
    round_chosen = false
WHERE pst.competition_round_id IS NOT NULL
    AND {$derived}
    {$unlinkScope}
    AND NOT EXISTS (
        SELECT 1
        FROM competition_round cr
        INNER JOIN competition_round_puzzle crp ON crp.round_id = cr.id
        WHERE cr.id = pst.competition_round_id
            AND cr.competition_id = pst.competition_id
            AND cr.category = pst.puzzling_type
            AND crp.puzzle_id = pst.puzzle_id
    )
SQL,
            $parameters,
        );

        /** @var list<string> $newlyLinkedUnfinished */
        $newlyLinkedUnfinished = json_decode((string) $changed['newly_linked_unfinished'], true, flags: JSON_THROW_ON_ERROR);
        $this->unfinishedResultsJoinTheirRound($newlyLinkedUnfinished);

        return ['linked' => (int) $changed['linked'], 'unlinked' => (int) $changed['unlinked'] + (int) $unlinked];
    }

    /**
     * Unfinished results this run linked to a round they were not in before (docs/features/competitions-management/
     * unfinished-results-plan.md, "Typed time limit") take the round's time limit - the same for everyone in it:
     *  1. a round without a limit takes the limit its newly linked results *typed* (`time_limit_typed`: recorded while
     *     there was no round, never one a round gave them) - only when they agree on one, never at an event imported from
     *     a results sheet, and not when it would put more than half of the round's finished times (of at least three) over
     *     it - by the rule RoundTimeLimitFromResult applies on a save; the round records the earliest such result's
     *     player and moment, the results' limit is the round's from then on;
     *  2. every newly linked result of a round with a limit follows that limit (its time spent too, without a later total)
     *     - unless its later total is within it, then it keeps what it had (as UnfinishedResultsFollowRoundLimit does);
     *     the time it kept going into an extra time (kept_going_seconds) stays while it is over the new limit, as
     *     UnfinishedResult::fromInput() keeps it, and is its time spent then.
     * Only the ids this run newly linked - an organiser clearing a limit, or a cron run that links nothing new, changes
     * nothing here (no scan of the table). Set-based on purpose: it runs after the flush, beside the two statements above.
     *
     * @param list<string> $timeIds
     */
    private function unfinishedResultsJoinTheirRound(array $timeIds): void
    {
        if ($timeIds === []) {
            return;
        }

        $guardMinFinished = RoundTimeLimitFromResult::GUARD_MIN_FINISHED;

        $this->database->executeStatement(
            <<<SQL
WITH typed AS (
    SELECT pst.competition_round_id AS round_id,
        MIN(pst.time_limit_seconds) AS limit_seconds,
        (ARRAY_AGG(pst.player_id ORDER BY pst.tracked_at, pst.id))[1] AS player_id,
        MIN(pst.tracked_at) AS filled_at
    FROM puzzle_solving_time pst
    WHERE pst.id IN (:timeIds)
        AND pst.time_limit_typed = true
        AND pst.time_limit_seconds IS NOT NULL
    GROUP BY pst.competition_round_id
    HAVING COUNT(DISTINCT pst.time_limit_seconds) = 1
        AND MIN(pst.time_limit_seconds) % 60 = 0
),
fill AS (
    SELECT typed.*
    FROM typed
    INNER JOIN competition_round cr ON cr.id = typed.round_id
    WHERE cr.minutes_limit IS NULL
        AND NOT EXISTS (SELECT 1 FROM event_results_sheet_tab tab WHERE tab.competition_id = cr.competition_id)
        AND NOT EXISTS (
            SELECT 1
            FROM (
                SELECT COUNT(*) AS finished,
                    COUNT(*) FILTER (WHERE finished.seconds_to_solve > typed.limit_seconds) AS over
                FROM puzzle_solving_time finished
                WHERE finished.competition_round_id = typed.round_id
                    AND finished.seconds_to_solve IS NOT NULL
                    AND finished.pieces_placed IS NULL
                    AND finished.relay_result_id IS NULL
                    AND finished.suspicious = false
            ) counts
            WHERE counts.finished >= {$guardMinFinished} AND counts.over * 2 > counts.finished
        )
)
UPDATE competition_round cr
SET minutes_limit = fill.limit_seconds / 60,
    minutes_limit_filled_by_id = fill.player_id,
    minutes_limit_filled_at = fill.filled_at
FROM fill
WHERE cr.id = fill.round_id
    AND cr.minutes_limit IS NULL
SQL,
            ['timeIds' => $timeIds],
            ['timeIds' => ArrayParameterType::STRING],
        );

        $this->database->executeStatement(
            <<<SQL
UPDATE puzzle_solving_time pst
SET time_limit_seconds = cr.minutes_limit * 60,
    seconds_spent = COALESCE(pst.finished_later_seconds, CASE WHEN pst.kept_going_seconds > cr.minutes_limit * 60 THEN pst.kept_going_seconds END, cr.minutes_limit * 60),
    time_limit_typed = false,
    kept_going_seconds = CASE WHEN pst.kept_going_seconds > cr.minutes_limit * 60 THEN pst.kept_going_seconds END
FROM competition_round cr
WHERE pst.id IN (:timeIds)
    AND cr.id = pst.competition_round_id
    AND cr.minutes_limit IS NOT NULL
    AND pst.pieces_placed IS NOT NULL
    AND pst.seconds_to_solve IS NULL
    AND (pst.finished_later_seconds IS NULL OR pst.finished_later_seconds > cr.minutes_limit * 60)
    AND (pst.time_limit_seconds IS DISTINCT FROM cr.minutes_limit * 60 OR pst.time_limit_typed = true)
SQL,
            ['timeIds' => $timeIds],
            ['timeIds' => ArrayParameterType::STRING],
        );
    }
}
