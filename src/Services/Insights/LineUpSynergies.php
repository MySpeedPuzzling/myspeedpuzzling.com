<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetLineUpSynergyInputs;
use SpeedPuzzling\Web\Results\Insights\GroupResultMember;
use SpeedPuzzling\Web\Results\Insights\LineUpSynergy;
use SpeedPuzzling\Web\Results\Insights\LineUpSynergyList;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSetLoader;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupRowInputs;
use SpeedPuzzling\Web\Value\GroupModelParameters;
use SpeedPuzzling\Web\Value\SynergyVerdict;

/**
 * Insights "How you do together" (docs/features/pair-team-predictions/README.md "As built (step 6)"): for each pair/team
 * of the viewer, the two parts of the pair/team model the estimates are made of -
 * - the rule part = what the members' own paces predict: c × D ÷ R (the v2 fit's coordination factor of the size, a
 *   first try, an average puzzle (D = 1) of the piece count they solve most, R = Σ 1 / (paceᵢ × e^driftᵢ) now);
 * - the synergy s = the pair's/team's stored residual sums faded to now (half-life 180 days) and shrunk toward its
 *   members' offsets in all their pairs/teams with the fit's κ - shown as e^s − 1, "x % faster together".
 * Both come from GroupPredictionModel::predictRow() on inputs built like the forward path's (GroupForwardInputs), so s
 * is exactly the synergy inside every estimate of the line-up - never actual ÷ the full prediction (which would make
 * every pair "as expected").
 *
 * Shown with honesty: no number below MIN_RESULTS compared results (s would be mostly the members' offsets with other
 * people - D8: no fact about one partner alone), "early read" while the line-up's own faded weight is below κ, nothing
 * of s with a guest or a member without a pace (s then absorbs that person's unknown pace - it is no chemistry).
 * One statement (GetLineUpSynergyInputs); fails closed without a v2 fit or its state.
 */
readonly final class LineUpSynergies
{
    /** The compared results a line-up needs before its synergy is shown as a number */
    public const int MIN_RESULTS = 5;
    /** Within this of the paces' prediction (either way) a line-up is "as expected" */
    public const float AS_EXPECTED = 0.03;

    public function __construct(
        private GetLineUpSynergyInputs $getLineUpSynergyInputs,
        private GroupForwardInputs $groupForwardInputs,
        private ClockInterface $clock,
    ) {
    }

    /**
     * One pair/team of the viewer - its own page. Null for somebody else's, one with a blocked member, or without a fit.
     */
    public function forTeam(string $viewerId, string $teamId): null|LineUpSynergy
    {
        return $this->load($viewerId, $teamId)->all()[0] ?? null;
    }

    public function forViewer(string $viewerId): LineUpSynergyList
    {
        return $this->load($viewerId, null);
    }

    private function load(string $viewerId, null|string $teamId): LineUpSynergyList
    {
        $viewerId = strtolower($viewerId);
        $now = $this->clock->now();
        $rows = $this->getLineUpSynergyInputs->rows($viewerId, $now, GroupPredictionModel::MODEL_VERSION, $teamId);

        if ($rows === []) {
            return LineUpSynergyList::none();
        }

        $first = $rows[0];

        if (!is_string($first['fit_parameters']) || $first['scaling_exponent'] === null || !is_string($first['members'])) {
            return LineUpSynergyList::none();
        }

        /** @var array<mixed> $fit */
        $fit = json_decode($first['fit_parameters'], true, flags: JSON_THROW_ON_ERROR);
        $parameters = GroupModelParameters::fromArray($fit);

        if ($parameters->modelVersion !== GroupPredictionModel::MODEL_VERSION) {
            return LineUpSynergyList::none();
        }

        [$timeline, $memberStates] = $this->groupForwardInputs->membersOf($first['members'], (float) $first['scaling_exponent']);
        $at = (float) $now->getTimestamp();
        $pairs = [];
        $teams = [];
        $coordination = [];

        foreach ($rows as $row) {
            /** @var list<array{0: null|string, 1: null|string, 2: null|string, 3: null|string, 4: null|bool}> $people */
            $people = json_decode($row['people'], true, flags: JSON_THROW_ON_ERROR);
            $playerIds = [];
            $partners = [];
            $guests = 0;

            foreach ($people as [$playerId, $guestName, $name, $code, $private]) {
                $isViewer = $playerId !== null && strtolower($playerId) === $viewerId;

                if ($playerId !== null) {
                    $playerIds[] = strtolower($playerId);
                } else {
                    $guests++;
                }

                if ($isViewer) {
                    continue;
                }

                $hidden = $playerId !== null && $private === true;
                $partners[] = new GroupResultMember(
                    playerId: $hidden ? null : $playerId,
                    guestName: $playerId === null ? $guestName : null,
                    name: $hidden ? null : $name,
                    code: $hidden ? null : $code,
                    hidden: $hidden,
                    blocked: false,
                );
            }

            $size = count($people);
            $pieces = (int) $row['pieces_count'];
            $compared = (int) ($row['team_results'] ?? 0);
            [$rate, $rateWithoutDrift, $known] = GroupResultSetLoader::rates($timeline, [...$playerIds, ...array_fill(0, $guests, null)], $pieces, $at, $at);
            $verdict = SynergyVerdict::NoSoloPace;
            $effect = null;
            $earlyRead = false;
            $ruleSeconds = null;

            if ($size >= 2 && $known === $size) {
                $states = [];

                foreach ($playerIds as $playerId) {
                    $states[] = $memberStates[$playerId] ?? [0, 0.0, 0, 0.0];
                }

                $teamWeights = (float) ($row['team_weight_sum'] ?? 0.0);
                $teamLast = $row['team_last_ts'] !== null ? (float) $row['team_last_ts'] : $at;
                $prediction = GroupPredictionModel::predictRow($parameters, new GroupRowInputs(
                    at: $at,
                    members: $size,
                    unknown: 0,
                    rate: $rate,
                    rateWithoutDrift: $rateWithoutDrift,
                    first: true,
                    knowers: 0,
                    competition: false,
                    k: 0,
                    sumLog: 0.0,
                    score: null,
                    imageLog: null,
                    experience: $compared,
                    teamWeights: $teamWeights,
                    teamSum: (float) ($row['team_residual_sum'] ?? 0.0),
                    teamLast: $teamLast,
                    memberStates: $states,
                    ownEarlier: null,
                    puzzleWeight: 0.0,
                    puzzleSum: 0.0,
                    puzzleLast: $at,
                ), withWindows: false);

                $ruleSeconds = (int) round(exp($prediction->base));
                $coordinationSize = min($size, GroupPredictionModel::LARGEST_SIZE);
                $coordination[$coordinationSize] ??= exp(GroupPredictionModel::firstTryCoordination($parameters, $size)) - 1.0;

                if ($compared >= self::MIN_RESULTS) {
                    [$fadedWeight] = GroupPredictionModel::fadedTeam($teamWeights, 0.0, $teamLast, $compared, $at, $parameters);
                    $effect = exp($prediction->synergy) - 1.0;
                    $earlyRead = $fadedWeight < $parameters->kappaKnown;
                    $verdict = match (true) {
                        $effect <= -self::AS_EXPECTED => SynergyVerdict::GreatMatch,
                        $effect >= self::AS_EXPECTED => SynergyVerdict::FasterApart,
                        default => SynergyVerdict::AsExpected,
                    };
                } else {
                    $verdict = SynergyVerdict::NotSureYet;
                }
            }

            $lineUp = new LineUpSynergy(
                teamId: $row['team_id'],
                teamName: $row['team_name'],
                size: $size,
                partners: $partners,
                resultsTogether: (int) $row['results_count'],
                resultsCompared: $compared,
                verdict: $verdict,
                effect: $effect,
                earlyRead: $earlyRead,
                ruleSeconds: $ruleSeconds,
                piecesCount: $pieces,
                lastTogetherAt: $row['last_together_at'] !== null ? new DateTimeImmutable($row['last_together_at']) : null,
                archived: $row['archived'],
            );

            if ($size === 2) {
                $pairs[] = $lineUp;
            } else {
                $teams[] = $lineUp;
            }
        }

        usort($pairs, self::order(...));
        usort($teams, self::order(...));
        ksort($coordination);

        return new LineUpSynergyList($pairs, $teams, $coordination);
    }

    /**
     * What the solo paces of these people predict together: a first try of an average puzzle of $pieces pieces, in
     * seconds - the same rule part as every row's ruleSeconds. Null when somebody has no pace or there is no fit.
     *
     * @param list<string> $playerIds everybody, the viewer included
     */
    public function combinedPace(array $playerIds, int $pieces): null|int
    {
        $playerIds = array_values(array_unique(array_map(strtolower(...), $playerIds)));
        $now = $this->clock->now();
        $row = count($playerIds) >= 2 ? $this->getLineUpSynergyInputs->ofPlayers($playerIds, $now, GroupPredictionModel::MODEL_VERSION) : null;

        if ($row === null) {
            return null;
        }

        /** @var array<mixed> $fit */
        $fit = json_decode($row['fit_parameters'], true, flags: JSON_THROW_ON_ERROR);
        $parameters = GroupModelParameters::fromArray($fit);

        if ($parameters->modelVersion !== GroupPredictionModel::MODEL_VERSION) {
            return null;
        }

        [$timeline, $memberStates] = $this->groupForwardInputs->membersOf($row['members'], (float) $row['scaling_exponent']);
        $at = (float) $now->getTimestamp();
        [$rate, $rateWithoutDrift, $known] = GroupResultSetLoader::rates($timeline, $playerIds, $pieces, $at, $at);

        if ($known !== count($playerIds) || $rate <= 0.0) {
            return null;
        }

        return (int) round(exp(GroupPredictionModel::predictRow($parameters, new GroupRowInputs(
            at: $at,
            members: count($playerIds),
            unknown: 0,
            rate: $rate,
            rateWithoutDrift: $rateWithoutDrift,
            first: true,
            knowers: 0,
            competition: false,
            k: 0,
            sumLog: 0.0,
            score: null,
            imageLog: null,
            experience: 0,
            teamWeights: 0.0,
            teamSum: 0.0,
            teamLast: $at,
            memberStates: array_map(static fn (string $playerId): array => $memberStates[$playerId] ?? [0, 0.0, 0, 0.0], $playerIds),
            ownEarlier: null,
            puzzleWeight: 0.0,
            puzzleSum: 0.0,
            puzzleLast: $at,
        ), withWindows: false)->base));
    }

    /**
     * The latest together first (Jan 2026-12-22: the people you puzzle with now, not the one-off line-ups of years
     * ago), whatever the comparison says; the ones the viewer archived last
     */
    private static function order(LineUpSynergy $a, LineUpSynergy $b): int
    {
        return $a->archived <=> $b->archived
            ?: $b->lastTogetherAt <=> $a->lastTogetherAt
            ?: $b->resultsTogether <=> $a->resultsTogether
            ?: strcmp($a->teamId, $b->teamId);
    }
}
