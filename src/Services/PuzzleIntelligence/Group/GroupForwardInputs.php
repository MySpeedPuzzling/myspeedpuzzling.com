<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetLineUpEstimateInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PaceTimeline;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerBaselineCalculator;
use SpeedPuzzling\Web\Value\GroupModelParameters;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * The forward path's inputs - "these line-ups × these puzzles, now" (docs/features/puzzle-intelligence/README.md "Pair
 * and team predictions: the forward path"): one statement (GetLineUpEstimateInputs), then per line-up × puzzle the
 * GroupRowInputs that GroupPredictionModel::predictRow() turns into the estimate - built the way the replay builds a
 * result's (GroupResultSetLoader / replay()), at now:
 * - the members' rates from a PaceTimeline of their latest pace-history rows, by GroupResultSetLoader::rates() - the
 *   loader's own code (rules 1 and 2, interpolation across piece counts, the direct row's drift);
 * - first try = no registered member has any time of the puzzle (the first-try rules: a member who has one holds or
 *   gave up the first try); a repeat after the line-up's own predictable earlier time on the puzzle = own;
 * - never at an event; the puzzle's shown difficulty (puzzle_difficulty) - not the replay's as-of timeline, see the
 *   README for what that changes;
 * - the synergy, member and H3 sums as the daily job stored them with the fit (GroupForwardState).
 *
 * Null = nothing to predict with (no fit of the shown version, no pace history yet): fails closed, never another
 * version. A puzzle that is secret, or a line-up with no member with a pace, is left out.
 */
readonly final class GroupForwardInputs
{
    /** Why build() skipped a line-up: nobody in it has a pace - no prediction is possible */
    public const string NOBODY_WITH_A_PACE = 'no member with a pace';

    public function __construct(
        private GetLineUpEstimateInputs $getLineUpEstimateInputs,
        private PlayerBaselineCalculator $baselineCalculator,
    ) {
    }

    /**
     * @param list<LineUp> $lineUps
     * @param list<string> $puzzleIds unique
     * @param null|array<string, string> $skipped
     * @param null|string $excludeTimeId a result being edited - it says nothing about what its own people need
     * @param-out array<string, string> $skipped why a line-up × puzzle the statement answered got no inputs ("position|puzzle id" => reason)
     * @return null|array{0: GroupModelParameters, 1: list<array{position: int, puzzleId: string, inputs: GroupRowInputs}>}
     */
    public function build(string $viewerId, array $lineUps, array $puzzleIds, DateTimeImmutable $now, null|array &$skipped = null, null|string $excludeTimeId = null): null|array
    {
        $skipped = [];
        $rows = $this->getLineUpEstimateInputs->rows(strtolower($viewerId), $lineUps, $puzzleIds, $now, GroupPredictionModel::MODEL_VERSION, $excludeTimeId);

        if ($rows === []) {
            return null;
        }

        $first = $rows[0];

        if (!is_string($first['fit_parameters']) || $first['scaling_exponent'] === null || !is_string($first['members'])) {
            return null;
        }

        /** @var array<mixed> $fit */
        $fit = json_decode($first['fit_parameters'], true, flags: JSON_THROW_ON_ERROR);
        $parameters = GroupModelParameters::fromArray($fit);

        if ($parameters->modelVersion !== GroupPredictionModel::MODEL_VERSION) {
            return null;
        }

        [$timeline, $memberStates] = $this->membersOf($first['members'], (float) $first['scaling_exponent']);
        $at = (float) $now->getTimestamp();
        $built = [];

        foreach ($rows as $row) {
            $lineUp = $lineUps[(int) $row['position']] ?? null;

            if ($lineUp === null || self::bool($row['secret'])) {
                $skipped[$row['position'] . '|' . $row['puzzle_id']] = 'secret';

                continue;
            }

            $people = [...$lineUp->playerIds, ...array_fill(0, $lineUp->guestCount, null)];
            $pieces = (int) $row['pieces_count'];
            [$rate, $rateWithoutDrift, $known] = GroupResultSetLoader::rates($timeline, $people, $pieces, $at, $at);

            if ($known === 0 || count($people) < 2) {
                $skipped[$row['position'] . '|' . $row['puzzle_id']] = $known === 0 ? self::NOBODY_WITH_A_PACE : 'one person';

                continue;
            }

            $knowers = (int) $row['knowers'];
            $firstTry = $knowers === 0;
            $states = [];

            foreach ($lineUp->playerIds as $playerId) {
                $states[] = $memberStates[$playerId] ?? [0, 0.0, 0, 0.0];
            }

            $built[] = [
                'position' => (int) $row['position'],
                'puzzleId' => $row['puzzle_id'],
                'inputs' => new GroupRowInputs(
                    at: $at,
                    members: count($people),
                    unknown: count($people) - $known,
                    rate: $rate,
                    rateWithoutDrift: $rateWithoutDrift,
                    first: $firstTry,
                    knowers: $knowers,
                    competition: false,
                    k: (int) ($row['sample_size'] ?? 0),
                    sumLog: (float) ($row['sum_log_indices'] ?? 0.0),
                    score: $row['difficulty_score'] !== null ? (float) $row['difficulty_score'] : null,
                    imageLog: $row['image_log'] !== null ? (float) $row['image_log'] : null,
                    experience: (int) ($row['team_results'] ?? 0),
                    teamWeights: (float) ($row['team_weight_sum'] ?? 0.0),
                    teamSum: (float) ($row['team_residual_sum'] ?? 0.0),
                    teamLast: $row['team_last_ts'] !== null ? (float) $row['team_last_ts'] : $at,
                    memberStates: $states,
                    ownEarlier: !$firstTry && $row['own_seconds'] !== null ? log((float) $row['own_seconds']) : null,
                    puzzleWeight: (float) ($row['puzzle_weight_sum'] ?? 0.0),
                    puzzleSum: (float) ($row['puzzle_residual_sum'] ?? 0.0),
                    puzzleLast: $row['puzzle_last_ts'] !== null ? (float) $row['puzzle_last_ts'] : $at,
                ),
            ];
        }

        return [$parameters, $built];
    }

    /**
     * The `members` json of GetLineUpEstimateInputs::membersSql(): a PaceTimeline of every member's latest pace rows and
     * their offset sums by player id (lower case) - the one reader of it, shared with Insights' LineUpSynergies so both
     * feed predictRow() the same.
     *
     * @return array{0: PaceTimeline, 1: array<string, array{0: int, 1: float, 2: int, 3: float}>}
     */
    public function membersOf(string $membersJson, float $scalingExponent): array
    {
        $timeline = new PaceTimeline($this->baselineCalculator, $scalingExponent);
        /** @var array<string, array{0: int, 1: float, 2: int, 3: float}> $memberStates */
        $memberStates = [];
        /** @var null|list<array{0: string, 1: null|list<array{0: int|string, 1: int|string, 2: null|float|int|string, 3: float|int|string, 4: float|int|string}>, 2: null|int, 3: null|float|int, 4: null|int, 5: null|float|int}> $members */
        $members = json_decode($membersJson, true, flags: JSON_THROW_ON_ERROR);

        foreach ($members ?? [] as [$playerId, $paceRows, $results, $sum, $knownResults, $knownSum]) {
            foreach ($paceRows ?? [] as [$pieces, $baseline, $drift, $validFrom, $validFromTracked]) {
                $timeline->add($playerId, (int) $pieces, (float) $validFrom, (float) $validFromTracked, (int) $baseline, $drift === null ? null : (float) $drift);
            }

            $memberStates[$playerId] = [(int) $results, (float) $sum, (int) $knownResults, (float) $knownSum];
        }

        return [$timeline, $memberStates];
    }

    private static function bool(bool|int|string $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }
}
