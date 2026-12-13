<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetGroupMemberSoloCounts;
use SpeedPuzzling\Web\Query\GetGroupPredictionResults;
use SpeedPuzzling\Web\Query\GetGroupPuzzleFirstAttempts;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PaceHistoryReadiness;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PaceTimeline;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PaceTimelineLoader;

/**
 * Loads every pair/team result with its as-of inputs (GroupResultSet): the members' paces and drift before the solve
 * (the pace history with its rows' drift - PaceTimeline::paceBefore(), directRowBefore()) and the puzzle's shown
 * difficulty before it (GroupDifficultyTimeline), and model v3's members' solo volume (GetGroupMemberSoloCounts). Four
 * statements, two through a cursor; the pace history and the
 * puzzles' index events are released before it returns. Nothing before the pace history is built (an empty set).
 */
readonly final class GroupResultSetLoader
{
    public function __construct(
        private GetGroupPredictionResults $getGroupPredictionResults,
        private GetGroupPuzzleFirstAttempts $getGroupPuzzleFirstAttempts,
        private PaceTimelineLoader $paceTimelineLoader,
        private PaceHistoryReadiness $paceHistoryReadiness,
        private GetGroupMemberSoloCounts $getGroupMemberSoloCounts,
    ) {
    }

    public function load(DateTimeImmutable $now): GroupResultSet
    {
        return $this->loadWithLookups($now)[0];
    }

    /**
     * load() keeping the as-of lookups it built - the pace timeline and the puzzles' difficulty timeline - for the forward
     * path's parity check (GroupForwardParity: what the replay would feed a result added now). Null lookups = no pace
     * history yet.
     *
     * @return array{0: GroupResultSet, 1: null|PaceTimeline, 2: null|GroupDifficultyTimeline}
     */
    public function loadWithLookups(DateTimeImmutable $now): array
    {
        $set = new GroupResultSet();
        $scalingExponent = $this->paceHistoryReadiness->scalingExponent();

        if ($scalingExponent === null) {
            return [$set, null, null];
        }

        $timeline = $this->paceTimelineLoader->allWithRowStates($scalingExponent);
        $difficulty = GroupDifficultyTimeline::build($this->getGroupPuzzleFirstAttempts->rows(), $timeline);
        $teams = [];
        $puzzles = [];
        $players = [];
        $brands = [];
        // Model v3's members' solo volume, released when the set is built
        $soloCounts = $this->getGroupMemberSoloCounts->byTime();

        foreach ($this->getGroupPredictionResults->rows($now) as $row) {
            /** @var list<null|string> $members */
            $members = json_decode($row['members'], true, flags: JSON_THROW_ON_ERROR);
            $pieces = (int) $row['pieces_count'];
            $solved = (float) $row['solved_ts'];
            $tracked = (float) $row['tracked_ts'];
            $first = self::bool($row['first_attempt']);
            $unboxed = self::bool($row['unboxed']);
            $secret = self::bool($row['secret']);

            $set->memberStart[] = count($set->memberPlayers);
            [$rate, $rateWithoutDrift, $known] = self::rates($timeline, $members, $pieces, $solved, $tracked);

            foreach ($members as $playerId) {
                if ($playerId !== null) {
                    $set->memberPlayers[] = $players[$playerId] ??= count($players);
                }
            }

            [$k, $sumLog, $score] = $difficulty->at($row['puzzle_id'], $solved, $tracked);

            $set->id[] = $row['id'];
            $set->team[] = $teams[$row['team_id']] ??= count($teams);
            $set->puzzle[] = $puzzles[$row['puzzle_id']] ??= count($puzzles);
            $set->pieces[] = $pieces;
            $set->seconds[] = (int) $row['seconds_to_solve'];
            $set->solved[] = $solved;
            $set->tracked[] = $tracked;
            $set->first[] = $first;
            $set->competition[] = self::bool($row['competition']);
            $set->members[] = count($members);
            /** @var list<null|array{0: float|int|string, 1: float|int|string}> $memberFirst */
            $memberFirst = json_decode($row['member_first'], true, flags: JSON_THROW_ON_ERROR);
            $set->knowers[] = self::knowers($memberFirst, $solved, $tracked);
            $set->unknown[] = count($members) - $known;
            $set->rate[] = $rate;
            $set->rateWithoutDrift[] = $rateWithoutDrift;
            $set->k[] = $k;
            $set->sumLog[] = $sumLog;
            $set->score[] = $score;
            $set->imageLog[] = $secret || $row['image_log'] === null ? null : (float) $row['image_log'];
            $set->notPredictable[] = match (true) {
                $unboxed => GroupResultSet::NOT_PREDICTABLE_UNBOXED,
                $secret => GroupResultSet::NOT_PREDICTABLE_SECRET,
                $known === 0 || count($members) < 2 => GroupResultSet::NOT_PREDICTABLE_NO_PACE,
                default => 0,
            };
            $set->fingerprint[] = GroupPredictionModel::fingerprint($row['team_id'], $row['puzzle_id'], $pieces, $solved, $first, $unboxed, $secret);
            // Model v3's inputs
            $set->brand[] = $row['brand_id'] !== null ? $brands[$row['brand_id']] ??= count($brands) : -1;
            [$soloMin, $soloMax, $soloNone] = $soloCounts[$row['id']] ?? [0, 0, 0];
            $set->soloMin[] = $soloMin;
            $set->soloMax[] = $soloMax;
            $set->soloNone[] = $soloNone;
        }

        $set->teamIds = array_map(strval(...), array_keys($teams));
        $set->playerIds = array_map(strval(...), array_keys($players));
        $set->puzzleIds = array_map(strval(...), array_keys($puzzles));
        $set->brandIds = array_map(strval(...), array_keys($brands));
        unset($soloCounts);

        return [$set, $timeline, $difficulty];
    }

    /**
     * How many members had solved the puzzle before the result (model v2, H2 "who knows the puzzle"): their earliest
     * solve of it strictly before the result by the as-of tuple (solved, tracked) - never the result itself (the same
     * tuple) or a later one.
     *
     * @param list<null|array{0: float|int|string, 1: float|int|string}> $memberFirst per member its earliest solve of the puzzle [solved, tracked], null = none / a guest
     */
    public static function knowers(array $memberFirst, float $solved, float $tracked): int
    {
        $knowers = 0;

        foreach ($memberFirst as $first) {
            if ($first === null) {
                continue;
            }

            $firstSolved = (float) $first[0];

            if ($firstSolved < $solved || ($firstSolved === $solved && (float) $first[1] < $tracked)) {
                $knowers++;
            }
        }

        return $knowers;
    }

    /**
     * Σ 1 / (pace × e^drift) and Σ 1 / pace of the members with a pace at the piece count before the solve, and how
     * many they are. The drift is the member's own row's at that piece count (an interpolated pace has none - like the
     * shown model's first try). The forward path calls it too (GroupLineUpEstimateSource, a timeline of the members'
     * latest rows, at now).
     *
     * @param list<null|string> $members null = a guest
     * @return array{0: float, 1: float, 2: int}
     */
    public static function rates(PaceTimeline $timeline, array $members, int $pieces, float $solved, float $tracked): array
    {
        $rate = 0.0;
        $rateWithoutDrift = 0.0;
        $known = 0;

        foreach ($members as $playerId) {
            if ($playerId === null) {
                continue;
            }

            $pace = $timeline->paceBefore($playerId, $pieces, $solved, $tracked);

            if ($pace === null || $pace <= 0) {
                continue;
            }

            $drift = $timeline->directRowBefore($playerId, $pieces, $solved, $tracked)['drift'] ?? null;
            $rate += 1.0 / ($pace * exp($drift ?? 0.0));
            $rateWithoutDrift += 1.0 / $pace;
            $known++;
        }

        return [$rate, $rateWithoutDrift, $known];
    }

    private static function bool(bool|int|string $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }
}
