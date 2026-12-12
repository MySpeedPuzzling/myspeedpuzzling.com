<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Group;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSet;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupRowInputs;
use SpeedPuzzling\Web\Value\GroupModelParameters;

/**
 * The forward path's one calculator (docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward
 * path"): a result added after the last one is predicted by the replay exactly as GroupPredictionModel::predictRow()
 * predicts it from the stored state (forwardState()) - same centre, same window, same kind, bit for bit. Probes of every
 * kind (first try, repeat, own earlier time) and every size, for the shipped model and with H3 (puzzle) on.
 */
final class GroupForwardStateParityTest extends TestCase
{
    private const float START = 1_700_000_000.0;
    private const float DAY = 86400.0;
    private const float CUT = self::START + 500 * self::DAY;
    private const float PROBE_AT = self::START + 950 * self::DAY;

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function variants(): iterable
    {
        yield 'shipped' => [GroupPredictionModel::KILLED_PARTS];
        yield 'shipped + puzzle (H3)' => [array_values(array_diff(GroupPredictionModel::KILLED_PARTS, [GroupModelParameters::PART_PUZZLE]))];
    }

    /**
     * @param list<string> $off
     */
    #[DataProvider('variants')]
    public function testAResultAddedNowIsPredictedFromTheStoredStateAsTheReplayPredictsIt(array $off): void
    {
        $set = self::varied();
        $model = new GroupPredictionModel();
        $parameters = $model->fit($set, self::CUT, 0.5, $off, GroupPredictionModel::MODEL_VERSION);
        $state = $model->forwardState($set, $parameters);
        [$withProbes, $probes] = self::withProbes($set);
        $replay = $model->replay($withProbes, $parameters);
        $compared = [];

        foreach ($probes as $i => $ownEarlier) {
            $team = $withProbes->team[$i];
            $puzzle = $withProbes->puzzle[$i];
            $memberStates = [];

            foreach ($withProbes->registeredMembers($i) as $player) {
                $memberStates[] = $state->members[$player] ?? [0, 0.0, 0, 0.0];
            }

            $teamState = $state->teams[$team] ?? [0.0, 0.0, self::PROBE_AT, 0];
            $puzzleState = $state->puzzles[$puzzle] ?? [0.0, 0.0, self::PROBE_AT];
            $forward = GroupPredictionModel::predictRow($parameters, new GroupRowInputs(
                at: self::PROBE_AT,
                members: $withProbes->members[$i],
                unknown: $withProbes->unknown[$i],
                rate: $withProbes->rate[$i],
                rateWithoutDrift: $withProbes->rateWithoutDrift[$i],
                first: $withProbes->first[$i],
                knowers: $withProbes->knowers[$i],
                competition: false,
                k: $withProbes->k[$i],
                sumLog: $withProbes->sumLog[$i],
                score: $withProbes->score[$i],
                imageLog: $withProbes->imageLog[$i],
                experience: $teamState[3],
                teamWeights: $teamState[0],
                teamSum: $teamState[1],
                teamLast: $teamState[2],
                memberStates: $memberStates,
                ownEarlier: $ownEarlier,
                puzzleWeight: $puzzleState[0],
                puzzleSum: $puzzleState[1],
                puzzleLast: $puzzleState[2],
            ));

            self::assertNotNull($replay->centre[$i]);
            self::assertSame($replay->kind[$i], $forward->kind, "Probe {$i}");
            self::assertSame($replay->experience[$i], $teamState[3], "Probe {$i}: experience");
            self::assertSame($replay->centre[$i], $forward->centre, "Probe {$i}: centre");
            self::assertSame($replay->window[$i], $forward->window, "Probe {$i}: window");
            self::assertSame($replay->rough[$i], $forward->rough, "Probe {$i}: rough");
            self::assertSame($replay->puzzleOffset[$i], $forward->puzzleOffset, "Probe {$i}: puzzle offset");
            $compared[$forward->kind . ' ' . GroupPredictionModel::sizeLabel($withProbes->members[$i]) . ($teamState[3] > 0 ? ' together' : ' new')] = true;
        }

        // Not vacuous: every kind, pairs and teams, line-ups with and without results together, windows fitted
        foreach ([GroupReplay::KIND_FIRST, GroupReplay::KIND_REPEAT, GroupReplay::KIND_OWN] as $kind) {
            self::assertNotSame([], array_filter(array_keys($compared), static fn (string $key): bool => str_starts_with($key, $kind . ' ')), "No {$kind} probe compared");
        }

        self::assertArrayHasKey(GroupReplay::KIND_FIRST . ' ' . GroupPredictionModel::sizeLabel(2) . ' together', $compared);
        self::assertGreaterThanOrEqual(6, count($compared));
        self::assertNotNull($replay->window[array_key_first($probes)]);

        if ($parameters->isOn(GroupModelParameters::PART_PUZZLE)) {
            self::assertNotSame([], array_filter(array_keys($probes), static fn (int $i): bool => $replay->puzzleOffset[$i] !== null && $replay->puzzleOffset[$i] !== 0.0), 'H3 on: some probe carries a puzzle offset');
        }
    }

    /**
     * One probe per line-up whose people are in no other probe (a probe's result feeds its members' and its puzzle's
     * sums for the next ones), all at the same moment after every result: a first try on an unseen puzzle, a repeat on a
     * puzzle of the set, or the line-up's own puzzle again.
     *
     * @return array{0: GroupResultSet, 1: array<int, null|float>} the set with the probes, the probes' indices => own earlier log time
     */
    private static function withProbes(GroupResultSet $set): array
    {
        $probeSet = clone $set;
        $lastPredictable = [];
        $teamRow = [];
        $solvedBy = [];

        for ($i = 0; $i < $set->count(); $i++) {
            $teamRow[$set->team[$i]] = $i;
            $solvedBy[$set->team[$i]][$set->puzzle[$i]] = true;

            if ($set->isPredictable($i)) {
                $lastPredictable[$set->team[$i]][$set->puzzle[$i]] = log($set->seconds[$i]);
            }
        }

        ksort($teamRow);
        $usedPlayers = [];
        $usedPuzzles = [];
        $probes = [];
        $n = 0;

        foreach ($teamRow as $team => $row) {
            $players = $set->registeredMembers($row);

            if ($players === [] || array_intersect($players, array_keys($usedPlayers)) !== []) {
                continue;
            }

            $kind = $n % 3;
            $own = $lastPredictable[$team] ?? [];

            if ($kind === 2 && $own === []) {
                $kind = 1;
            }

            // A repeat on a puzzle other line-ups solved (with H3 on it carries their evidence), never this one's own
            $other = (7 * $n) % 401;

            while (isset($solvedBy[$team][$other]) || isset($usedPuzzles[$other])) {
                $other = ($other + 1) % 401;
            }

            [$puzzle, $first, $knowers, $ownEarlier] = match ($kind) {
                0 => [10_000 + $n, true, 0, null],
                1 => [$other, false, 1, null],
                default => [array_key_last($own), false, min(2, count($players)), $own[array_key_last($own)]],
            };
            $usedPuzzles[$puzzle] = true;

            foreach ($players as $player) {
                $usedPlayers[$player] = true;
            }

            $probeSet->memberStart[] = count($probeSet->memberPlayers);
            array_push($probeSet->memberPlayers, ...$players);
            $probeSet->id[] = 'probe-' . $n;
            $probeSet->team[] = $team;
            $probeSet->puzzle[] = $puzzle;
            $probeSet->pieces[] = 500;
            $probeSet->seconds[] = 3600;
            $probeSet->solved[] = self::PROBE_AT;
            $probeSet->tracked[] = self::PROBE_AT;
            $probeSet->first[] = $first;
            $probeSet->competition[] = false;
            $probeSet->members[] = $set->members[$row];
            $probeSet->knowers[] = $knowers;
            $probeSet->unknown[] = $set->unknown[$row];
            $probeSet->rate[] = $set->rate[$row];
            $probeSet->rateWithoutDrift[] = $set->rateWithoutDrift[$row];
            $probeSet->k[] = $n % 4 === 0 ? 2 : 12;
            $probeSet->sumLog[] = $n % 4 === 0 ? 0.1 : 0.6;
            $probeSet->score[] = $n % 4 === 0 ? null : 1.05;
            $probeSet->imageLog[] = $n % 8 === 0 ? 0.12 : null;
            $probeSet->notPredictable[] = 0;
            $probeSet->fingerprint[] = 'f';
            $probes[$probeSet->count() - 1] = $ownEarlier;
            $n++;
        }

        return [$probeSet, $probes];
    }

    /**
     * A varied set: pairs and teams up to 7, guests, shared players and puzzles, unrated puzzles, picture estimates,
     * competitions, first tries and repeats, results the model cannot predict.
     */
    private static function varied(): GroupResultSet
    {
        mt_srand(7);
        $rows = [];

        for ($team = 0; $team < 160; $team++) {
            $size = [2, 2, 2, 2, 3, 4, 5, 6, 7][mt_rand(0, 8)];
            $unknown = mt_rand(0, 9) < 7 ? 0 : mt_rand(1, $size - 1);
            $players = [];

            for ($p = 0; $p < $size - $unknown; $p++) {
                $players[] = mt_rand(0, 220);
            }

            $players = array_values(array_unique($players));
            $synergy = 0.15 * (mt_rand() / mt_getrandmax() - 0.5);
            $pace = 2000 + 2000 * mt_rand() / mt_getrandmax();

            for ($r = 0, $n = mt_rand(1, 30); $r < $n; $r++) {
                $puzzle = mt_rand(0, 400);
                $day = 900 * mt_rand() / mt_getrandmax();
                $score = mt_rand(0, 9) < 2 ? null : exp(0.2 * (mt_rand() / mt_getrandmax() - 0.5));
                $k = $score === null ? mt_rand(0, 4) : mt_rand(5, 40);
                $rows[] = [$team, $puzzle, (int) max(1, round(exp(log(1.2) + log($score ?? 1.0) + log($pace / $size) + $synergy + 0.2 * (mt_rand() / mt_getrandmax() - 0.5)))), $day, count($players) / $pace, $score, $size, $unknown, $players, $k, mt_rand(0, 4) === 0, mt_rand(0, 3) > 0, mt_rand(0, 9) === 0 ? GroupResultSet::NOT_PREDICTABLE_NO_PACE : 0, mt_rand(0, 2)];
            }
        }

        usort($rows, static fn (array $a, array $b): int => $a[3] <=> $b[3]);
        $set = new GroupResultSet();

        foreach ($rows as [$team, $puzzle, $seconds, $day, $rate, $score, $size, , $players, $k, $competition, $first, $notPredictable, $knowers]) {
            $set->memberStart[] = count($set->memberPlayers);
            array_push($set->memberPlayers, ...$players);
            $set->id[] = 'time-' . count($set->id);
            $set->team[] = $team;
            $set->puzzle[] = $puzzle;
            $set->pieces[] = 500;
            $set->seconds[] = $seconds;
            $set->solved[] = self::START + $day * self::DAY;
            $set->tracked[] = self::START + $day * self::DAY + 5;
            $set->first[] = $first;
            $set->competition[] = $competition;
            $set->members[] = $size;
            $set->knowers[] = min($knowers, $size);
            $set->unknown[] = $size - count($players);
            $set->rate[] = $rate;
            $set->rateWithoutDrift[] = $rate * 1.02;
            $set->k[] = $k;
            $set->sumLog[] = $k * 0.05;
            $set->score[] = $score;
            $set->imageLog[] = $k < 3 && $team % 3 === 0 ? 0.1 : null;
            $set->notPredictable[] = $notPredictable;
            $set->fingerprint[] = 'f';
        }

        return $set;
    }
}
