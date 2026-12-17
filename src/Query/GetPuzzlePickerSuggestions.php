<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PuzzlePickerPick;
use SpeedPuzzling\Web\Results\PuzzlePickerSuggestion;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\CandidateCentreSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Value\PuzzlePickerCriteria;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzlePickerGap;
use SpeedPuzzling\Web\Value\PuzzlePickerOrder;
use SpeedPuzzling\Web\Value\PuzzlePickerSource;
use SpeedPuzzling\Web\Value\TasteState;

/**
 * Read model of the puzzle picker ("What should I solve next?").
 *
 * Shape: filter → seeded sample → hydrate. Everything the filters need is
 * bounded by the player's own history (their solves, collection items and
 * lent/borrowed rows), aggregated at runtime in CTEs; the candidate set is
 * ordered by md5(seed || id) so the same seed always yields the same order
 * (offset paging never repeats or skips, links are reproducible) and only the
 * LIMIT rows are joined to manufacturer / statistics / difficulty.
 *
 * Semantics (design doc §6.3): "solved" = any solving time of mine incl. duo /
 * team rows I own and team rows where I am a participant — the same meaning as
 * the "Unsolved puzzles" page; my fastest / first / latest use solo,
 * non-suspicious, timed solves; "when solved" = COALESCE(finished_at, tracked_at).
 * A null player (guest) leaves every personal CTE empty.
 *
 * Precision filters (all null-tolerant, so an unset filter costs nothing):
 * the solve-count range covers "never" / "solved before" / "between N and M";
 * "not solved since" compares my last solve (incl. team solves) with a
 * timestamp computed from the clock and keeps never-solved puzzles unless asked
 * not to; "my time" compares one of my solo times with a threshold (no solo
 * time = no match); "only these collections" reads the collection ids
 * aggregated per item, the system collection being the NULL collection_id
 * (has_system); "community results" needs puzzle_statistics before the LIMIT.
 *
 * Insights layer (members, design doc §6.4): only when an insights filter is
 * active are puzzle_difficulty / player_baseline / puzzle_statistics joined
 * *before* the LIMIT. My personal predictions (bulk GetPlayerPredictions, PHP)
 * are handed to SQL as unnest(ids, seconds); the statistical fallback is the
 * calculator's centre in SQL (StatisticalInputsSql::centreSql(): pace × difficulty
 * × drift, shrunk difficulty for 1-4 indices, the 500-scaled pace for thin sizes),
 * so one query still does the filtering, the gap ordering and the sampling.
 */
readonly final class GetPuzzlePickerSuggestions
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private GetPlayerPredictions $getPlayerPredictions,
    ) {
    }

    /**
     * STEP 2 HOOK (docs/features/pair-team-predictions/README.md, the Picker's "Who's solving?"): the time the
     * "I have about N minutes" budget compares. Today the viewer's own (solo) prediction even while a line-up is
     * solving - the Picker says so under "Who's solving?". The forward path returns the line-up's prediction here once
     * it has one in SQL (and drops the note).
     */
    public static function budgetPredictionSql(null|LineUp $solving): string
    {
        return 'pr.predicted_seconds';
    }

    /**
     * True while the budget still runs on the solo prediction for a chosen line-up (the Picker's note)
     */
    public static function budgetIgnoresLineUp(null|LineUp $solving): bool
    {
        return $solving !== null && self::budgetPredictionSql($solving) === self::budgetPredictionSql(null);
    }

    /**
     * @param null|list<string> $onlyPuzzleIds the whole pool: the puzzles people bring to an event
     *     (docs/features/collections/event-collections.md, GetEventCollectionPuzzles::idsOf()) - also one that waits for
     *     approval, it stands on the table. Null = the source of the criteria
     */
    public function pick(PuzzlePickerCriteria $criteria, null|string $playerId, int $limit, int $offset = 0, null|LineUp $solving = null, null|array $onlyPuzzleIds = null): PuzzlePickerPick
    {
        if ($onlyPuzzleIds === []) {
            return new PuzzlePickerPick([], 0);
        }

        $now = $this->clock->now();
        $params = [
            'now' => $now->format('Y-m-d H:i:s'),
            'playerId' => $playerId,
            // Collections picked by name are the source themselves, also a list that does not count as owned
            'source' => $criteria->collectionIds !== [] ? PuzzlePickerSource::Any->value : $criteria->source->value,
            'includeLentOut' => $criteria->includeLentOut ? 1 : 0,
            'solvedMin' => $criteria->solvedMin,
            'solvedMax' => $criteria->solvedMax,
            'notSolvedSince' => $criteria->sinceAmount !== null
                ? $now->modify($criteria->sinceUnit->modifier($criteria->sinceAmount))->format('Y-m-d H:i:s')
                : null,
            'sinceRequireSolved' => $criteria->sinceRequireSolved ? 1 : 0,
            'seed' => $criteria->seed ?? '',
            'limit' => $limit,
            'offset' => $offset,
        ];
        $types = [];
        $poolCondition = 'p.approved = true';

        if ($onlyPuzzleIds !== null) {
            $poolCondition = 'p.id IN (:onlyPuzzleIds)';
            $params['onlyPuzzleIds'] = $onlyPuzzleIds;
            $types['onlyPuzzleIds'] = ArrayParameterType::STRING;
            // Somebody brings it - that I lent my own copy out does not matter
            $params['includeLentOut'] = 1;
        }

        // --- Free precision filters: my times, my collections, community results ---

        $myTimeCondition = '';

        if ($criteria->myTime !== null && $criteria->myTimeSeconds() !== null) {
            // Column and operator come from enums, never from the request
            $myTimeCondition = sprintf('AND s.%s %s :myTimeSeconds', $criteria->myTime->column(), $criteria->myTimeOperator->sql());
            $params['myTimeSeconds'] = $criteria->myTimeSeconds();
        }

        $collectionsCondition = '';

        if ($criteria->collectionIds !== []) {
            // The system collection has no id (collection_id IS NULL), hence the has_system flag
            $collectionsCondition = 'AND ((:includeSystemCollection = 1 AND mi.has_system) OR mi.collection_ids && :collectionIds::uuid[])';
            $params['includeSystemCollection'] = $criteria->includesSystemCollection() ? 1 : 0;
            $params['collectionIds'] = '{' . implode(',', $criteria->customCollectionIds()) . '}';
        }

        $piecesCondition = '';

        if ($criteria->pieces !== []) {
            $ranges = [];

            foreach ($criteria->pieces as $index => [$min, $max]) {
                $ranges[] = "((:piecesMin{$index}::int IS NULL OR p.pieces_count >= :piecesMin{$index}) AND (:piecesMax{$index}::int IS NULL OR p.pieces_count <= :piecesMax{$index}))";
                $params["piecesMin{$index}"] = $min;
                $params["piecesMax{$index}"] = $max;
            }

            $piecesCondition = 'AND (' . implode(' OR ', $ranges) . ')';
        }

        $brandCondition = '';

        if ($criteria->brandIds !== []) {
            $brandCondition = 'AND p.manufacturer_id IN (:brandIds)';
            $params['brandIds'] = $criteria->brandIds;
            $types['brandIds'] = ArrayParameterType::STRING;
        }

        // --- Insights layer: joined and computed before the LIMIT only when asked for ---

        $needsPredictions = $playerId !== null && $criteria->needsPredictions();
        $needsDifficulty = $needsPredictions || $criteria->difficultyTiers !== [];
        $needsCommunityAverage = $criteria->predictedMaxMinutes !== null && $criteria->usesPersonalPrediction() === false;
        $needsStatistics = $needsCommunityAverage || $criteria->community !== null;

        $insightsJoins = '';
        $insightsConditions = '';
        $predictedSelect = 'NULL::int AS predicted_seconds, NULL::int AS gap_seconds,';
        $innerOrder = 'md5(:seed || p.id::text)';
        $outerOrder = 'md5(:seed || picked.puzzle_id::text)';

        if ($needsDifficulty) {
            $insightsJoins .= "\n    LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = p.id";
        }

        if ($criteria->difficultyTiers !== []) {
            $insightsConditions .= "\n        AND pd.confidence <> 'insufficient' AND pd.difficulty_tier IN (:difficultyTiers)";
            $params['difficultyTiers'] = $criteria->difficultyTiers;
            $types['difficultyTiers'] = ArrayParameterType::INTEGER;
        }

        if ($needsStatistics) {
            $insightsJoins .= "\n    LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = p.id";
        }

        if ($needsCommunityAverage) {
            $insightsConditions .= "\n        AND ps.average_time_solo <= :predictedMaxSeconds";
            $params['predictedMaxSeconds'] = $criteria->predictedMaxMinutes * 60;
        }

        if ($criteria->community !== null) {
            $insightsConditions .= "\n        AND " . $criteria->community->sqlCondition('ps.solved_times_solo_count');
        }

        $predictionCte = '';

        if ($playerId !== null && $needsPredictions) {
            $personalPredictions = self::predictionsJson($this->getPlayerPredictions->forAllSolvedPuzzles($playerId));
            $candidate = $this->getPlayerPredictions->candidateOf($playerId);
            $candidateCentre = $candidate !== null
                ? CandidateCentreSql::centreSql(
                    $candidate[0],
                    $this->getPlayerPredictions->candidatePaces($playerId),
                    is_numeric($candidate[1]['candidate_first_tries'] ?? null) ? (int) $candidate[1]['candidate_first_tries'] : null,
                    $candidate[0]->taste !== null ? TasteState::fromJson($candidate[1]['candidate_taste_state'] ?? null, count($candidate[0]->taste->weights)) : null,
                )
                : null;

            if ($candidate !== null) {
                // The shown v7 (PREDICTION_SHOWN_MODEL): the candidate's centre in SQL, the paces by piece count from PHP
                // (pinned equal to the cards by the tests); no prediction at all for a player without a pace anywhere
                [$predictionCte, $centreJoins, $centre, $centreParams] = $candidateCentre ?? ['', '', 'NULL::int', []];
            } else {
                // The statistical fallback is TimePredictionCalculator::statistical()'s centre in SQL (pinned equal by the tests)
                [$centreCte, $centreJoins, $centre, $centreParams] = StatisticalInputsSql::centreSql($this->getPlayerPredictions->modelParameters($playerId));
                $predictionCte = StatisticalInputsSql::ownPaceCte() . ',' . $centreCte;
            }

            $params = [...$params, ...$centreParams];

            $insightsJoins .= <<<SQL

    {$centreJoins}
    CROSS JOIN LATERAL (
        -- The player's predictions of solved puzzles: a lookup in one constant jsonb object, for the puzzles they solved
        -- only (my_solves), no join - a join of the unnested arrays was planned as a nested loop over every candidate
        -- (seconds on the heaviest player)
        SELECT COALESCE(
            CASE WHEN s.puzzle_id IS NOT NULL THEN (CAST(:personalPredictions AS jsonb) ->> p.id::text)::int END,
            {$centre}
        ) AS predicted_seconds
    ) pr
    CROSS JOIN LATERAL (
        SELECT CASE WHEN COALESCE(s.solve_count_solo, 0) > 0 THEN s.fastest_seconds - pr.predicted_seconds END AS gap_seconds
    ) gp
SQL;
            $params['personalPredictions'] = $personalPredictions;
            $predictedSelect = 'pr.predicted_seconds, gp.gap_seconds,';

            if ($criteria->predictedMaxMinutes !== null) {
                $insightsConditions .= "\n        AND " . self::budgetPredictionSql($solving) . " <= :predictedMaxSeconds";
                $params['predictedMaxSeconds'] = $criteria->predictedMaxMinutes * 60;
            }

            if ($criteria->gap === PuzzlePickerGap::Slower) {
                $insightsConditions .= "\n        AND gp.gap_seconds >= :gapMinSeconds";
                $params['gapMinSeconds'] = $criteria->gapMinSeconds();
            } elseif ($criteria->gap === PuzzlePickerGap::Faster) {
                $insightsConditions .= "\n        AND gp.gap_seconds <= -1 * :gapMinSeconds";
                $params['gapMinSeconds'] = $criteria->gapMinSeconds();
            }

            if ($criteria->order === PuzzlePickerOrder::GapSlower) {
                $innerOrder = 'gp.gap_seconds DESC NULLS LAST, ' . $innerOrder;
                $outerOrder = 'picked.gap_seconds DESC NULLS LAST, ' . $outerOrder;
            } elseif ($criteria->order === PuzzlePickerOrder::GapFaster) {
                $innerOrder = 'gp.gap_seconds ASC NULLS LAST, ' . $innerOrder;
                $outerOrder = 'picked.gap_seconds ASC NULLS LAST, ' . $outerOrder;
            }
        }

        // The player's solves - an unfinished result is not one (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('pst');

        $owned = OwnedCollectionItem::joinedCondition('c');
        // What is still on the picked list, not what was finished on it
        $open = OpenCollectionItem::joinedCondition('ci', 'c');

        $query = <<<SQL
WITH RECURSIVE {$predictionCte} my_solves AS (
    SELECT
        pst.puzzle_id,
        count(*) AS solve_count_any,
        count(*) FILTER (WHERE pst.puzzling_type = 'solo' AND pst.suspicious = false AND pst.seconds_to_solve IS NOT NULL) AS solve_count_solo,
        min(pst.seconds_to_solve) FILTER (WHERE pst.puzzling_type = 'solo' AND pst.suspicious = false AND pst.seconds_to_solve IS NOT NULL) AS fastest_seconds,
        (array_agg(pst.seconds_to_solve ORDER BY COALESCE(pst.finished_at, pst.tracked_at) ASC, pst.tracked_at ASC)
            FILTER (WHERE pst.puzzling_type = 'solo' AND pst.suspicious = false AND pst.seconds_to_solve IS NOT NULL))[1] AS first_seconds,
        (array_agg(pst.seconds_to_solve ORDER BY COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC)
            FILTER (WHERE pst.puzzling_type = 'solo' AND pst.suspicious = false AND pst.seconds_to_solve IS NOT NULL))[1] AS latest_seconds,
        min(pst.seconds_to_solve) FILTER (WHERE pst.puzzling_type = 'duo' AND pst.suspicious = false) AS fastest_pair_seconds,
        min(pst.seconds_to_solve) FILTER (WHERE pst.puzzling_type = 'team' AND pst.suspicious = false) AS fastest_team_seconds,
        count(*) FILTER (WHERE pst.seconds_to_solve IS NULL AND pst.suspicious = false) AS relax_solve_count,
        max(COALESCE(pst.finished_at, pst.tracked_at)) AS last_solved_at
    FROM puzzle_solving_time pst
    WHERE :playerId::uuid IS NOT NULL
        AND pst.player_id = :playerId
        AND {$countsAsSolve}
    GROUP BY pst.puzzle_id
),
my_team_solves AS (
    SELECT
        pst.puzzle_id,
        count(*) AS solve_count,
        min(pst.seconds_to_solve) FILTER (WHERE pst.puzzling_type = 'duo' AND pst.suspicious = false) AS fastest_pair_seconds,
        min(pst.seconds_to_solve) FILTER (WHERE pst.puzzling_type = 'team' AND pst.suspicious = false) AS fastest_team_seconds,
        count(*) FILTER (WHERE pst.seconds_to_solve IS NULL AND pst.suspicious = false) AS relax_solve_count,
        max(COALESCE(pst.finished_at, pst.tracked_at)) AS last_solved_at
    FROM puzzle_solving_time pst
    WHERE :playerId::uuid IS NOT NULL
        AND pst.team IS NOT NULL
        AND pst.player_id <> :playerId
        AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND {$countsAsSolve}
    GROUP BY pst.puzzle_id
),
my_items AS (
    SELECT
        ci.puzzle_id,
        array_remove(array_agg(ci.collection_id), NULL) AS collection_ids,
        bool_or(ci.collection_id IS NULL) AS has_system,
        bool_or({$owned}) AS owned
    FROM collection_item ci
    LEFT JOIN collection c ON c.id = ci.collection_id
    WHERE :playerId::uuid IS NOT NULL
        AND ci.player_id = :playerId
        AND {$open}
    GROUP BY ci.puzzle_id
),
lent_out AS (
    SELECT DISTINCT lp.puzzle_id
    FROM lent_puzzle lp
    WHERE :playerId::uuid IS NOT NULL
        AND lp.owner_player_id = :playerId
),
borrowed AS (
    SELECT DISTINCT lp.puzzle_id
    FROM lent_puzzle lp
    WHERE :playerId::uuid IS NOT NULL
        AND lp.current_holder_player_id = :playerId
),
picked AS (
    SELECT
        p.id AS puzzle_id,
        COALESCE(s.solve_count_any, 0) + COALESCE(ts.solve_count, 0) AS my_solve_count_any,
        COALESCE(s.solve_count_solo, 0) AS my_solve_count_solo,
        s.fastest_seconds AS my_fastest_seconds,
        s.first_seconds AS my_first_seconds,
        s.latest_seconds AS my_latest_seconds,
        LEAST(s.fastest_pair_seconds, ts.fastest_pair_seconds) AS my_fastest_pair_seconds,
        LEAST(s.fastest_team_seconds, ts.fastest_team_seconds) AS my_fastest_team_seconds,
        COALESCE(s.relax_solve_count, 0) + COALESCE(ts.relax_solve_count, 0) AS my_relax_solve_count,
        GREATEST(s.last_solved_at, ts.last_solved_at) AS my_last_solved_at,
        COALESCE(mi.owned, FALSE) AS in_my_collection,
        (b.puzzle_id IS NOT NULL) AS is_borrowed,
        (lo.puzzle_id IS NOT NULL) AS is_lent_out,
        {$predictedSelect}
        count(*) OVER () AS total_matching
    FROM puzzle p
    LEFT JOIN my_solves s ON s.puzzle_id = p.id
    LEFT JOIN my_team_solves ts ON ts.puzzle_id = p.id
    LEFT JOIN my_items mi ON mi.puzzle_id = p.id
    LEFT JOIN lent_out lo ON lo.puzzle_id = p.id
    LEFT JOIN borrowed b ON b.puzzle_id = p.id{$insightsJoins}
    WHERE {$poolCondition}
        AND (p.hide_until IS NULL OR p.hide_until < :now::timestamp)
        AND (
            :source = 'any'
            OR (:source = 'mine' AND (mi.owned OR b.puzzle_id IS NOT NULL))
            OR (:source = 'not_mine' AND mi.owned IS NOT TRUE)
        )
        AND (:includeLentOut = 1 OR lo.puzzle_id IS NULL)
        {$collectionsCondition}
        AND COALESCE(s.solve_count_any, 0) + COALESCE(ts.solve_count, 0) >= :solvedMin
        AND (:solvedMax::int IS NULL OR COALESCE(s.solve_count_any, 0) + COALESCE(ts.solve_count, 0) <= :solvedMax)
        AND (
            :notSolvedSince::timestamp IS NULL
            OR GREATEST(s.last_solved_at, ts.last_solved_at) IS NULL
            OR GREATEST(s.last_solved_at, ts.last_solved_at) < :notSolvedSince::timestamp
        )
        AND (:sinceRequireSolved = 0 OR GREATEST(s.last_solved_at, ts.last_solved_at) IS NOT NULL)
        {$myTimeCondition}
        {$piecesCondition}
        {$brandCondition}{$insightsConditions}
    ORDER BY {$innerOrder}
    LIMIT :limit OFFSET :offset
)
SELECT
    picked.puzzle_id,
    picked.my_solve_count_any,
    picked.my_solve_count_solo,
    picked.my_fastest_seconds,
    picked.my_first_seconds,
    picked.my_latest_seconds,
    picked.my_fastest_pair_seconds,
    picked.my_fastest_team_seconds,
    picked.my_relax_solve_count,
    picked.my_last_solved_at,
    picked.in_my_collection,
    picked.is_borrowed,
    picked.is_lent_out,
    picked.predicted_seconds,
    picked.gap_seconds,
    picked.total_matching,
    p.name AS puzzle_name,
    p.identification_number AS puzzle_identification_number,
    p.ean AS puzzle_ean,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    m.id AS manufacturer_id,
    m.name AS manufacturer_name,
    COALESCE(ps.solved_times_solo_count, 0) AS community_solved_count_solo,
    ps.average_time_solo AS community_average_time_solo,
    pd.difficulty_tier,
    pd.confidence AS difficulty_confidence
FROM picked
JOIN puzzle p ON p.id = picked.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = p.id
LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = p.id
ORDER BY {$outerOrder}
SQL;

        $rows = $this->database
            ->executeQuery($query, $params, $types)
            ->fetchAllAssociative();

        $totalMatching = 0;
        $suggestions = [];

        foreach ($rows as $row) {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_identification_number: null|string,
             *     puzzle_ean: null|string,
             *     manufacturer_id: null|string,
             *     manufacturer_name: null|string,
             *     pieces_count: int,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string|float,
             *     community_solved_count_solo: int|string,
             *     community_average_time_solo: null|int|string,
             *     my_solve_count_any: int|string,
             *     my_solve_count_solo: int|string,
             *     my_fastest_seconds: null|int|string,
             *     my_first_seconds: null|int|string,
             *     my_latest_seconds: null|int|string,
             *     my_fastest_pair_seconds: null|int|string,
             *     my_fastest_team_seconds: null|int|string,
             *     my_relax_solve_count: int|string,
             *     my_last_solved_at: null|string,
             *     in_my_collection: bool,
             *     is_borrowed: bool,
             *     is_lent_out: bool,
             *     difficulty_tier: null|int|string,
             *     difficulty_confidence: null|string,
             *     predicted_seconds: null|int|string,
             *     gap_seconds: null|int|string,
             *     total_matching: int|string,
             * } $row
             */
            $totalMatching = (int) $row['total_matching'];
            unset($row['total_matching']);

            $suggestions[] = PuzzlePickerSuggestion::fromDatabaseRow($row);
        }

        return new PuzzlePickerPick($suggestions, $totalMatching);
    }

    /**
     * @param array<string, TimePredictionResult> $predictions by puzzle id
     */
    private static function predictionsJson(array $predictions): string
    {
        return json_encode(
            array_map(static fn (TimePredictionResult $prediction): int => $prediction->predictedSeconds, $predictions),
            JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT,
        );
    }
}
