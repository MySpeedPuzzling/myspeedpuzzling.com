<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\SuspiciousTimeCaseCard;
use SpeedPuzzling\Web\Results\SuspiciousTimeCompared;
use SpeedPuzzling\Web\Results\SuspiciousTimeComparison;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;
use SpeedPuzzling\Web\Value\PaceReferences;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SuspicionInput;
use SpeedPuzzling\Web\Value\TimeVerificationPrivacy;

/**
 * The other people's times on the puzzles of the "Too slow" cards (docs/features/suspicious-time-review.md, "Too slow: the
 * others and the bar"): is the whole puzzle slow, or only the raised time? One line per person (a pair/team is one) - their
 * first counting result of the same puzzle and kind - against what was expected of **them**, as the scan sees it: the
 * stored prediction, else baseline × difficulty (SuspiciousTimeClassifier::expectation()); a person with neither is left
 * out. A pair/team has no expectation of its own and is compared with what most pairs/teams take.
 *
 * A popular puzzle has thousands of results: at most PEOPLE of them are read, every n-th by id - the same ones on every load. One statement
 * per kind of puzzling on the page (solo, pairs, teams), and the stored references for pairs/teams.
 *
 * Moderator tooling like the cards: a moderator gets nothing of a private player's time, not even in the counts
 * (TimeVerificationPrivacy).
 */
readonly final class GetSuspiciousTimeComparisons
{
    /** People read per puzzle - enough to tell a slow puzzle from one slow time */
    public const int PEOPLE = 30;

    public function __construct(
        private Connection $database,
        private GetSuspiciousTimeReferences $getSuspiciousTimeReferences,
    ) {
    }

    /**
     * The cards of cases shown on their own, each with the raised time in its place among the others - and the cases of
     * the puzzle cards, one comparison per puzzle and kind of puzzling (the card lists the raised times itself).
     *
     * @param list<SuspiciousTimeCaseCard> $cases
     * @param list<SuspiciousTimeCaseCard> $puzzleCardCases
     * @return array{cases: array<string, SuspiciousTimeComparison>, puzzles: array<string, list<SuspiciousTimeComparison>>} by case id, by puzzle id
     */
    public function of(array $cases, array $puzzleCardCases, bool $isAdmin): array
    {
        $puzzleIds = [];

        foreach ([...$cases, ...$puzzleCardCases] as $case) {
            $puzzleIds[$case->puzzlingType->value][$case->puzzleId] = $case->puzzleId;
        }

        $people = [];

        foreach ($puzzleIds as $type => $ids) {
            $people[$type] = $this->people(PuzzlingType::from($type), array_values($ids), $isAdmin);
        }

        $ofCases = [];

        foreach ($cases as $case) {
            $raised = self::raisedLine($case);

            if ($raised !== null) {
                $found = $people[$case->puzzlingType->value][$case->puzzleId] ?? null;
                $ofCases[$case->caseId] = SuspiciousTimeComparison::of($case->puzzlingType, [$raised], $found['lines'] ?? [], $found['outOf'] ?? null, withRaisedLines: true);
            }
        }

        $raisedOnPuzzles = [];

        foreach ($puzzleCardCases as $case) {
            $raised = self::raisedLine($case);

            if ($raised !== null) {
                // The queue's order: of two raised times of one person the first is the surer one
                $raisedOnPuzzles[$case->puzzleId][$case->puzzlingType->value][$raised->personId] ??= $raised;
            }
        }

        $ofPuzzles = [];

        foreach ($raisedOnPuzzles as $puzzleId => $byType) {
            foreach ($byType as $type => $raised) {
                $found = $people[$type][$puzzleId] ?? null;
                $ofPuzzles[$puzzleId][] = SuspiciousTimeComparison::of(PuzzlingType::from($type), array_values($raised), $found['lines'] ?? [], $found['outOf'] ?? null, withRaisedLines: false);
            }
        }

        return ['cases' => $ofCases, 'puzzles' => $ofPuzzles];
    }

    private static function raisedLine(SuspiciousTimeCaseCard $case): null|SuspiciousTimeCompared
    {
        $expected = $case->expectedSeconds ?? $case->communityMedianSeconds();

        if ($case->seconds === null || $case->seconds <= 0 || $expected === null || $expected <= 0) {
            return null;
        }

        return new SuspiciousTimeCompared(
            personId: $case->puzzlingTeamId ?? $case->playerId,
            playerId: $case->playerId,
            playerName: $case->playerName,
            playerCode: $case->playerCode,
            playerPrivate: $case->playerPrivate,
            seconds: $case->seconds,
            expectedSeconds: $expected,
            raised: true,
        );
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, array{lines: list<SuspiciousTimeCompared>, outOf: null|int}> by puzzle id
     */
    private function people(PuzzlingType $puzzlingType, array $puzzleIds, bool $isAdmin): array
    {
        $people = self::PEOPLE;
        // The kind is written out: the board's index is a partial one (solo)
        $counting = "o.puzzling_type = '{$puzzlingType->value}' AND o.suspicious = false AND o.seconds_to_solve > 0 AND o.player_id IS NOT NULL";
        $trackerShown = TimeVerificationPrivacy::sqlTrackerShown($isAdmin, 'o.player_id');
        $firstOnTop = 'COALESCE(o.finished_at, o.tracked_at), o.tracked_at, o.id';

        // The statistical model's prediction of the time, as the scan reads it (GetSuspiciousTimeCandidates)
        $candidateShown = ShownPredictionModel::candidateShownSql('pst');
        $predictable = "CASE WHEN {$candidateShown} THEN stp.predictable ELSE pst.predictable END";
        $predicted = "CASE WHEN {$candidateShown} THEN stp.predicted_seconds ELSE pst.predicted_seconds END";
        $statisticalVersion = ShownPredictionModel::statisticalVersionSql('pst');

        // Solo: everybody of the puzzle from the board's index alone, the first result only of those picked. A pair/team
        // has no such index - and few results
        [$everybody, $firstResult] = $puzzlingType === PuzzlingType::Solo
            ? [
                "SELECT o.player_id AS person_id, NULL::uuid AS time_id FROM puzzle_solving_time o WHERE o.puzzle_id = p.id AND {$counting} AND {$trackerShown} GROUP BY o.player_id",
                "SELECT o.id FROM puzzle_solving_time o WHERE o.puzzle_id = p.id AND o.player_id = picked.person_id AND {$counting} ORDER BY {$firstOnTop} LIMIT 1",
            ]
            : [
                "SELECT DISTINCT ON (COALESCE(o.puzzling_team_id, o.player_id)) COALESCE(o.puzzling_team_id, o.player_id) AS person_id, o.id AS time_id FROM puzzle_solving_time o WHERE o.puzzle_id = p.id AND {$counting} AND {$trackerShown} ORDER BY COALESCE(o.puzzling_team_id, o.player_id), {$firstOnTop}",
                'SELECT picked.time_id AS id',
            ];

        /** @var list<array{puzzle_id: string, people_count: int, person_id: string, seconds_to_solve: int, pieces_count: int, predicted_seconds: null|int, baseline_seconds: null|int, difficulty_score: null|float|string, player_id: string, player_name: null|string, player_code: string, is_private: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    p.id AS puzzle_id,
    p.pieces_count,
    picked.people_count,
    picked.person_id,
    pst.seconds_to_solve,
    CASE WHEN {$predictable} = true AND stp.difficulty_source IS DISTINCT FROM 'shrunk' AND stp.pace_source IS DISTINCT FROM 'scaled_500' THEN {$predicted} END AS predicted_seconds,
    pb.baseline_seconds,
    CASE WHEN pd.confidence <> 'insufficient' THEN pd.difficulty_score END AS difficulty_score,
    pl.id AS player_id, pl.name AS player_name, pl.code AS player_code, pl.is_private
FROM puzzle p
CROSS JOIN LATERAL (
    SELECT numbered.*
    FROM (
        SELECT everybody.*, ROW_NUMBER() OVER (ORDER BY everybody.person_id) AS place, COUNT(*) OVER () AS people_count
        FROM ({$everybody}) everybody
    ) numbered
    -- All of them, or every n-th one
    WHERE numbered.people_count <= {$people}
        OR numbered.place * {$people} / numbered.people_count > (numbered.place - 1) * {$people} / numbered.people_count
    LIMIT {$people}
) picked
CROSS JOIN LATERAL ({$firstResult}) first_result
JOIN puzzle_solving_time pst ON pst.id = first_result.id
JOIN player pl ON pl.id = pst.player_id
LEFT JOIN solving_time_prediction stp ON stp.time_id = pst.id AND stp.predictor = 'statistical' AND stp.model_version = {$statisticalVersion}
LEFT JOIN player_baseline pb ON pb.player_id = pst.player_id AND pb.pieces_count = p.pieces_count
LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = p.id
WHERE p.id IN (:puzzleIds) AND p.pieces_count > 0
SQL, [
            'puzzleIds' => $puzzleIds,
        ], [
            'puzzleIds' => ArrayParameterType::STRING,
        ]);

        $references = $puzzlingType !== PuzzlingType::Solo && $rows !== [] ? $this->getSuspiciousTimeReferences->stored() : new PaceReferences([]);
        $found = [];

        foreach ($rows as $row) {
            $found[$row['puzzle_id']] ??= ['lines' => [], 'outOf' => $row['people_count'] > self::PEOPLE ? $row['people_count'] : null];

            $expected = $puzzlingType === PuzzlingType::Solo
                ? SuspiciousTimeClassifier::expectation(new SuspicionInput(
                    piecesCount: $row['pieces_count'],
                    seconds: $row['seconds_to_solve'],
                    puzzlingType: $puzzlingType,
                    predictedSeconds: $row['predicted_seconds'],
                    baselineSeconds: $row['baseline_seconds'],
                    difficultyScore: $row['difficulty_score'] !== null ? (float) $row['difficulty_score'] : null,
                    // Their pace on other puzzles is a query of its own per person - the scan's last resort only
                    paceFactor: null,
                    references: $references,
                ))[0]
                : $references->for($row['pieces_count'], $puzzlingType)?->medianSeconds($row['pieces_count']);

            if ($expected === null || $expected <= 0) {
                continue;
            }

            $found[$row['puzzle_id']]['lines'][] = new SuspiciousTimeCompared(
                personId: $row['person_id'],
                playerId: $row['player_id'],
                playerName: $row['player_name'],
                playerCode: $row['player_code'],
                playerPrivate: $row['is_private'],
                seconds: $row['seconds_to_solve'],
                expectedSeconds: $expected,
            );
        }

        return $found;
    }
}
