<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Group;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSet;
use SpeedPuzzling\Web\Value\GroupModelParameters;

/**
 * The pair/team model on synthetic pairs and teams whose true synergy is known: it learns the synergy as of each
 * result (never from the result itself or later ones), shrinks it, keeps the coordination rule for everything else and
 * calibrates its windows; the reference predicts only what GroupExpectation's rule can.
 */
final class GroupPredictionModelTest extends TestCase
{
    private const float DAY = 86400.0;
    private const float START = 1_700_000_000.0;
    private const float TAU = 0.5;

    public function testTheSynergyLearnedFromEarlierResultsBeatsTheCoordinationRuleOutOfPeriod(): void
    {
        [$set, $synergies] = self::synthetic(teams: 60, resultsPerTeam: 24);
        $cut = self::START + 360 * self::DAY;
        $model = new GroupPredictionModel();
        $parameters = $model->fit($set, $cut, self::TAU, GroupPredictionModel::KILLED_PARTS);
        $replay = $model->replay($set, $parameters);

        $model0 = 0.0;
        $rule = 0.0;
        $n = 0;
        $hits50 = 0;
        $hits80 = 0;

        for ($i = 0; $i < $set->count(); $i++) {
            if ($set->solved[$i] < $cut || $replay->kind[$i] !== GroupReplay::KIND_FIRST) {
                continue;
            }

            $y = log($set->seconds[$i]);
            $model0 += abs($y - (float) $replay->centre[$i]);
            $rule += abs($y - (float) $replay->base[$i]);
            $window = $replay->window[$i];
            self::assertNotNull($window);
            $hits50 += $y >= $window[1] && $y <= $window[2] ? 1 : 0;
            $hits80 += $y >= $window[0] && $y <= $window[3] ? 1 : 0;
            $n++;
        }

        self::assertGreaterThan(300, $n);
        self::assertLessThan(0.9 * $rule / $n, $model0 / $n, 'The synergy learned before each result cuts the error by more than 10 %');
        self::assertEqualsWithDelta(0.5, $hits50 / $n, 0.08, 'The 50 % window holds about half out of period');
        self::assertEqualsWithDelta(0.8, $hits80 / $n, 0.07);
        self::assertContains($parameters->kappaKnown, GroupPredictionModel::KAPPA_KNOWN_GRID);

        // The synergy of a team's last result follows its true synergy
        $last = [];

        for ($i = 0; $i < $set->count(); $i++) {
            $last[$set->team[$i]] = $i;
        }

        $truth = [];
        $learned = [];

        foreach ($last as $team => $i) {
            $truth[] = $synergies[$team];
            $learned[] = (float) $replay->synergy[$i];
        }

        self::assertGreaterThan(0.8, self::correlation($truth, $learned));
    }

    public function testAPredictionUsesNothingOfItsOwnResultOrLaterOnes(): void
    {
        [$set] = self::synthetic(teams: 10, resultsPerTeam: 12);
        $model = new GroupPredictionModel();
        $parameters = $model->fit($set, self::START + 200 * self::DAY, self::TAU);
        $before = $model->replay($set, $parameters);

        // Every result from the middle on ten times slower
        $middle = intdiv($set->count(), 2);

        $set->seconds = array_map(static fn (int $seconds, int $i): int => $i >= $middle ? 10 * $seconds : $seconds, $set->seconds, array_keys($set->seconds));

        $after = $model->replay($set, $parameters);

        for ($i = 0; $i <= $middle; $i++) {
            self::assertSame($before->centre[$i], $after->centre[$i], "Result {$i} is predicted as before");
        }

        self::assertNotSame($before->centre[$set->count() - 1], $after->centre[$set->count() - 1], 'A later result does see the slower ones before it');
    }

    public function testUnknownMembersCountWithTheKnownOnesMeanRate(): void
    {
        $set = new GroupResultSet();
        self::add($set, team: 0, puzzle: 0, seconds: 3600, day: 1, members: 2, unknown: 1, rate: 1 / 3000, score: 1.0);
        self::add($set, team: 1, puzzle: 0, seconds: 3600, day: 2, members: 2, unknown: 0, rate: 2 / 3000, score: 1.0);
        $parameters = self::parameters(coordination: ['2|1|0' => 0.2, '2|1|1' => 0.3]);
        $replay = (new GroupPredictionModel())->replay($set, $parameters);

        // A pair with a guest: R = 1/3000 × 2 people / 1 known - like the pair of two known 3000 s puzzlers, its own constant
        self::assertEqualsWithDelta(0.3 + log(1500), $replay->base[0], 1e-9);
        self::assertEqualsWithDelta(0.2 + log(1500), $replay->base[1], 1e-9);
        self::assertNull($replay->baselineCentre[0], 'The reference never predicts a pair/team with an unknown member');
        self::assertNotNull($replay->baselineCentre[1]);
    }

    public function testARepeatAfterTheSameTeamsOwnTimeStartsFromThatTime(): void
    {
        $set = new GroupResultSet();
        self::add($set, team: 0, puzzle: 7, seconds: 4000, day: 1);
        self::add($set, team: 1, puzzle: 7, seconds: 5000, day: 2, first: false);
        self::add($set, team: 0, puzzle: 7, seconds: 3500, day: 3, first: false);
        $parameters = self::parameters(repeatLogRatio: log(0.9), version: 1);
        $replay = (new GroupPredictionModel())->replay($set, $parameters);

        self::assertSame(GroupReplay::KIND_FIRST, $replay->kind[0]);
        self::assertSame(GroupReplay::KIND_REPEAT, $replay->kind[1], "Another team's repeat: the model");
        self::assertSame(GroupReplay::KIND_OWN, $replay->kind[2]);
        self::assertEqualsWithDelta(log(4000 * 0.9), $replay->centre[2], 1e-9);

        $off = (new GroupPredictionModel())->replay($set, self::parameters(repeatLogRatio: log(0.9), off: [GroupModelParameters::PART_OWN_REPEAT], version: 1));
        self::assertSame(GroupReplay::KIND_REPEAT, $off->kind[2]);

        // v2 (H2): another team's repeat is bucketed by who of its members knew the puzzle - none of them here
        $version2 = (new GroupPredictionModel())->replay($set, self::parameters(repeatLogRatio: log(0.9)));
        self::assertSame(GroupReplay::KIND_NONE, $version2->kind[1]);
        self::assertSame(GroupReplay::KIND_OWN, $version2->kind[2]);
    }

    public function testResultsThatCannotBePredictedGetNothing(): void
    {
        $set = new GroupResultSet();
        self::add($set, team: 0, puzzle: 0, seconds: 3600, day: 1, notPredictable: GroupResultSet::NOT_PREDICTABLE_NO_PACE);
        self::add($set, team: 0, puzzle: 1, seconds: 3600, day: 2, notPredictable: GroupResultSet::NOT_PREDICTABLE_UNBOXED);
        self::add($set, team: 0, puzzle: 2, seconds: 3600, day: 3, notPredictable: GroupResultSet::NOT_PREDICTABLE_SECRET);
        self::add($set, team: 0, puzzle: 3, seconds: 3600, day: 4);
        $replay = (new GroupPredictionModel())->replay($set, self::parameters());

        self::assertSame([null, null, null], array_slice($replay->centre, 0, 3));
        self::assertSame([null, null, null], array_slice($replay->baselineCentre, 0, 3));
        self::assertNotNull($replay->centre[3]);
        self::assertSame(0, $replay->experience[3], 'Results that cannot be predicted are not part of the synergy');
    }

    public function testTheDifficultyIsTheShownModelsAsOfTheResult(): void
    {
        $set = new GroupResultSet();
        self::add($set, team: 0, puzzle: 0, seconds: 1, day: 1, k: 7, sumLog: 1.0, score: 1.2);
        self::add($set, team: 0, puzzle: 0, seconds: 1, day: 1, k: 2, sumLog: 0.4, score: null, imageLog: 0.1);
        self::add($set, team: 0, puzzle: 0, seconds: 1, day: 1, k: 0, sumLog: 0.0, score: null, imageLog: 0.1);
        self::add($set, team: 0, puzzle: 0, seconds: 1, day: 1, k: 0, sumLog: 0.0, score: null);

        self::assertEqualsWithDelta(log(1.2), GroupPredictionModel::logDifficulty($set, 0, self::TAU)[0], 1e-12);
        self::assertSame('solves', GroupPredictionModel::logDifficulty($set, 0, self::TAU)[1]);
        self::assertEqualsWithDelta((0.4 + 0.5 * 0.1) / 2.5, GroupPredictionModel::logDifficulty($set, 1, self::TAU)[0], 1e-12);
        self::assertSame('shrunk', GroupPredictionModel::logDifficulty($set, 1, self::TAU)[1]);
        self::assertSame([0.1, 'image'], GroupPredictionModel::logDifficulty($set, 2, self::TAU));
        self::assertSame([0.0, 'none'], GroupPredictionModel::logDifficulty($set, 3, self::TAU));
    }

    public function testTheParametersSurviveTheirJson(): void
    {
        [$set] = self::synthetic(teams: 20, resultsPerTeam: 10);
        $parameters = (new GroupPredictionModel())->fit($set, self::START + 400 * self::DAY, self::TAU, [GroupModelParameters::PART_DECAY]);
        $json = json_decode(json_encode($parameters->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $decoded = GroupModelParameters::fromArray($json);

        self::assertEquals($parameters, $decoded);
        self::assertNull($decoded->halfLifeDays, 'Decay off');
        self::assertFalse($decoded->isOn(GroupModelParameters::PART_DECAY));
    }

    public function testTheFingerprintChangesWithWhatThePredictionWasMadeFor(): void
    {
        $base = GroupPredictionModel::fingerprint('team', 'puzzle', 500, 1000.0, true, false, false);

        self::assertSame($base, GroupPredictionModel::fingerprint('team', 'puzzle', 500, 1000.0, true, false, false));
        self::assertNotSame($base, GroupPredictionModel::fingerprint('other team', 'puzzle', 500, 1000.0, true, false, false));
        self::assertNotSame($base, GroupPredictionModel::fingerprint('team', 'puzzle', 500, 1000.0 + 86400, true, false, false));
        self::assertNotSame($base, GroupPredictionModel::fingerprint('team', 'puzzle', 500, 1000.0, false, false, false));
        self::assertNotSame($base, GroupPredictionModel::fingerprint('team', 'puzzle', 500, 1000.0, true, false, true));
        self::assertSame(['size 2', 'experience 3-9', 'unknown members 1', 'own earlier time'], GroupPredictionModel::slicesOfBucket('own|e3-9|u1|solves|2'));
        self::assertSame(['size 6+', 'experience 0', 'unknown members 2', 'knowers some', 'rough'], GroupPredictionModel::slicesOfBucket('some|e0|u2|image|6+|rough'));
        self::assertSame(['size 2', 'experience 10+', 'unknown members 0'], GroupPredictionModel::slicesOfBucket('first|e10+|u0|solves|2|firm'));
    }

    /**
     * Both versions share group_prediction_input: v1's stored fingerprints (made with its model version 1 in the hash)
     * must stay what they were, or the next daily run would rewrite every v1 row - its live ones as reconstructed.
     */
    public function testTheFingerprintIsStillVersionOnes(): void
    {
        self::assertSame(md5('1|team|puzzle|500|1000|1|0|0'), GroupPredictionModel::fingerprint('team', 'puzzle', 500, 1000.0, true, false, false));
    }

    /**
     * A fit of version 1 - stored before v2 existed, its `off` empty - has every v2 part off; v2's own parts switch.
     */
    public function testVersionOneHasNoneOfVersionTwosParts(): void
    {
        $version1 = GroupModelParameters::fromArray(['model_version' => 1, 'off' => []]);
        $version2 = GroupModelParameters::fromArray(['model_version' => 2, 'off' => [GroupModelParameters::PART_PUZZLE]]);

        foreach (GroupModelParameters::V2_PARTS as $part) {
            self::assertFalse($version1->isOn($part), $part);
            self::assertSame($part !== GroupModelParameters::PART_PUZZLE, $version2->isOn($part), $part);
        }

        self::assertTrue($version1->isOn(GroupModelParameters::PART_SYNERGY));
    }

    /**
     * The fit sees nothing from the cut on - its parameters (the v2 calibration's earlier fit and its 91 days included)
     * are the same whatever happened after it; and every prediction before a result stays the same when the result and
     * every later one change (the synergy, the puzzle offset, the knowers).
     */
    public function testVersionTwosFitAndPredictionsUseNothingLater(): void
    {
        [$set] = self::synthetic(teams: 60, resultsPerTeam: 24, sharedPuzzles: 30);
        $cut = self::START + 400 * self::DAY;
        $model = new GroupPredictionModel();
        $parameters = $model->fit($set, $cut, self::TAU);
        self::assertNotSame('-', $parameters->summary['puzzle_kappa']);
        $before = $model->replay($set, $parameters);

        $changed = clone $set;
        $changed->seconds = array_map(static fn (int $seconds, float $solved): int => $solved >= $cut ? 3 * $seconds : $seconds, $set->seconds, $set->solved);
        $changed->knowers = array_map(static fn (int $knowers, int $members, float $solved): int => $solved >= $cut ? $members : $knowers, $set->knowers, $set->members, $set->solved);

        $refitted = $model->fit($changed, $cut, self::TAU);
        self::assertEquals($parameters->toArray(), $refitted->toArray(), 'Nothing from the cut on is fitted');

        $after = $model->replay($changed, $parameters);

        for ($i = 0; $i < $set->count(); $i++) {
            if ($set->solved[$i] < $cut) {
                self::assertSame($before->centre[$i], $after->centre[$i], "Result {$i} before the cut is predicted as before");
                self::assertSame($before->window[$i], $after->window[$i]);
            }
        }

        self::assertNotSame($before->centre[$set->count() - 1], $after->centre[$set->count() - 1], 'A later result does see the slower ones before it');
    }

    /**
     * H3: a puzzle's "splits well" offset learns from its earlier results elsewhere - never from a result of the same
     * moment (an event import), never from a result at an event, and fades toward 0 with shrinkage.
     */
    public function testThePuzzleOffsetLearnsOnlyFromEarlierResultsElsewhere(): void
    {
        $set = new GroupResultSet();
        $moment = self::START + 10 * self::DAY;
        // Puzzle 7: three earlier results elsewhere 30 % faster than the rule, then two at the same moment, then one at an event
        self::add($set, team: 1, puzzle: 7, seconds: (int) round(1500 * exp(0.2) * 0.7), day: 1, players: [1, 2]);
        self::add($set, team: 2, puzzle: 7, seconds: (int) round(1500 * exp(0.2) * 0.7), day: 2, players: [3, 4]);
        self::add($set, team: 3, puzzle: 7, seconds: (int) round(1500 * exp(0.2) * 0.7), day: 3, players: [5, 6]);
        self::add($set, team: 4, puzzle: 7, seconds: 100, day: 0, players: [7, 8], solvedAt: $moment);
        self::add($set, team: 5, puzzle: 7, seconds: 100, day: 0, players: [9, 10], solvedAt: $moment);
        self::add($set, team: 6, puzzle: 7, seconds: 100, day: 11, players: [11, 12], competition: true);
        self::add($set, team: 7, puzzle: 7, seconds: 1500, day: 12, players: [13, 14]);
        $parameters = new GroupModelParameters(2, self::TAU, [GroupModelParameters::PART_SYNERGY, GroupModelParameters::PART_CALIBRATION], ['2|1|0' => 0.2], 3.0, 1.0, null, 5.0, [], [], [], 0.0, [], [], [], [], puzzleKappa: 1.0);
        $replay = (new GroupPredictionModel())->replay($set, $parameters, withWindows: false);

        self::assertSame(0.0, $replay->puzzleOffset[0], 'Nothing before the first result');
        $three = 3 * log(0.7) / (3 + 1.0);
        self::assertEqualsWithDelta($three, $replay->puzzleOffset[3], 1e-3, 'Three earlier results, shrunk with κ = 1');
        self::assertSame($replay->puzzleOffset[3], $replay->puzzleOffset[4], 'A result of the same moment does not feed it');
        // The two same-moment results (10× too fast) do feed later ones; the event result does not
        $five = (3 * log(0.7) + 2 * log(100 / (1500 * exp(0.2)))) / (5 + 1.0);
        self::assertEqualsWithDelta($five, $replay->puzzleOffset[5], 1e-3);
        self::assertEqualsWithDelta($five, $replay->puzzleOffset[6], 1e-3, 'The result at an event does not feed it');

        $off = (new GroupPredictionModel())->replay($set, new GroupModelParameters(2, self::TAU, [GroupModelParameters::PART_SYNERGY, GroupModelParameters::PART_PUZZLE], ['2|1|0' => 0.2], 3.0, 1.0, null, 5.0, [], [], [], 0.0, [], [], [], []), withWindows: false);
        self::assertSame($off->base[6], $off->centre[6], 'Switched off: the rule alone');
    }

    /**
     * H1: a coordination constant per actual size; a size without enough results from ln c = a + b ln size of its kind.
     * H2: a first try somebody knew, and a repeat by who knew the puzzle, have buckets of their own.
     */
    public function testCoordinationPerActualSizeAndByWhoKnewThePuzzle(): void
    {
        $set = new GroupResultSet();
        $day = 0;

        foreach ([2 => 0.2, 3 => 0.3, 4 => 0.4, 5 => 0.5] as $members => $logC) {
            for ($r = 0; $r < ($members === 5 ? 40 : 60); $r++) {
                // rate = members / 3000 (everybody 3000 s), D = 1: t = c × 3000 / members
                self::add($set, team: 100 * $members + $r, puzzle: $r, seconds: (int) round(exp($logC) * 3000 / $members), day: ++$day, members: $members, rate: $members / 3000);
            }
        }

        // Repeats all of whose members knew the puzzle: 10 % faster than first tries
        for ($r = 0; $r < 40; $r++) {
            self::add($set, team: 900 + $r, puzzle: $r, seconds: (int) round(exp(0.1) * 1500), day: ++$day, first: false, rate: 2 / 3000, knowers: 2);
        }

        // A team of 7: no bucket, the curve; a first try somebody knew: no bucket of its own, the first tries'
        self::add($set, team: 7000, puzzle: 1, seconds: 1000, day: ++$day, members: 7, rate: 7 / 3000);
        self::add($set, team: 7001, puzzle: 2, seconds: 1000, day: ++$day, rate: 2 / 3000, knowers: 1);
        $model = new GroupPredictionModel();
        $cut = self::START + ($day + 1) * self::DAY;
        $parameters = $model->fit($set, $cut, self::TAU, [GroupModelParameters::PART_CALIBRATION]);

        self::assertEqualsWithDelta(0.5, $parameters->coordination['5|1|0'], 1e-3, 'Size 5 has its own constant');
        self::assertEqualsWithDelta(0.1, $parameters->coordination['2|a|0'], 1e-3, 'A repeat everybody knew');
        self::assertArrayHasKey('1|0', $parameters->coordinationCurve);
        [$a, $b] = $parameters->coordinationCurve['1|0'];
        $replay = $model->replay($set, $parameters, withWindows: false);
        $last = $set->count() - 1;
        self::assertEqualsWithDelta($a + $b * log(6), (float) $replay->base[$last - 1] - log(3000 / 7), 1e-9, 'A team of 7 from the curve at 6+');
        self::assertEqualsWithDelta(0.2, (float) $replay->base[$last] - log(1500), 1e-3, "A first try somebody knew: the first tries' pair constant");
        self::assertSame(GroupReplay::KIND_FIRST_KNOWN, $replay->kind[$last]);

        // v1: GroupExpectation's sizes 2 / 3 / 4+ and first / repeat
        $version1 = $model->fit($set, $cut, self::TAU, [], 1);
        self::assertArrayNotHasKey('5|1|0', $version1->coordination);
        self::assertArrayHasKey('4|1|0', $version1->coordination);
        self::assertArrayHasKey('2|0|0', $version1->coordination);
        self::assertSame([], $version1->coordinationCurve);
    }

    /**
     * Pairs (two known members) with a true synergy each, solving rated puzzles over two years.
     *
     * @return array{0: GroupResultSet, 1: array<int, float>}
     */
    private static function synthetic(int $teams, int $resultsPerTeam, null|int $sharedPuzzles = null): array
    {
        mt_srand(42);
        $results = [];
        $synergies = [];

        for ($team = 0; $team < $teams; $team++) {
            $synergies[$team] = 0.15 * self::normal();
            $pace = 2500 + 1500 * mt_rand() / mt_getrandmax();

            for ($r = 0; $r < $resultsPerTeam; $r++) {
                $day = 730 * mt_rand() / mt_getrandmax();
                $score = exp(0.2 * self::normal());
                $seconds = (int) round(exp(log(1.2) + log($score) + log($pace / 2) + $synergies[$team] + 0.1 * self::normal()));
                $results[] = [$team, $sharedPuzzles !== null ? mt_rand(0, $sharedPuzzles - 1) : $team * 1000 + $r, $seconds, $day, 2 / $pace, $score];
            }
        }

        usort($results, static fn (array $a, array $b): int => $a[3] <=> $b[3]);
        $set = new GroupResultSet();

        foreach ($results as [$team, $puzzle, $seconds, $day, $rate, $score]) {
            self::add($set, team: $team, puzzle: $puzzle, seconds: max(1, $seconds), day: $day, rate: $rate, score: $score, players: [2 * $team, 2 * $team + 1]);
        }

        return [$set, $synergies];
    }

    /**
     * @param list<int> $players
     */
    private static function add(
        GroupResultSet $set,
        int $team,
        int $puzzle,
        int $seconds,
        float $day,
        bool $first = true,
        int $members = 2,
        int $unknown = 0,
        float $rate = 2 / 3000,
        int $k = 20,
        float $sumLog = 0.0,
        null|float $score = 1.0,
        null|float $imageLog = null,
        int $notPredictable = 0,
        array $players = [],
        int $knowers = 0,
        bool $competition = false,
        null|float $solvedAt = null,
    ): void {
        $set->memberStart[] = count($set->memberPlayers);
        array_push($set->memberPlayers, ...$players);
        $set->id[] = 'time-' . count($set->id);
        $set->team[] = $team;
        $set->puzzle[] = $puzzle;
        $set->pieces[] = 500;
        $set->seconds[] = $seconds;
        $set->solved[] = $solvedAt ?? self::START + $day * self::DAY;
        $set->tracked[] = $solvedAt ?? self::START + $day * self::DAY;
        $set->first[] = $first;
        $set->competition[] = $competition;
        $set->members[] = $members;
        $set->knowers[] = $knowers;
        $set->unknown[] = $unknown;
        $set->rate[] = $rate;
        $set->rateWithoutDrift[] = $rate;
        $set->k[] = $k;
        $set->sumLog[] = $sumLog;
        $set->score[] = $score;
        $set->imageLog[] = $imageLog;
        $set->notPredictable[] = $notPredictable;
        $set->fingerprint[] = md5((string) count($set->id));
    }

    /**
     * @param array<string, float> $coordination
     * @param list<string> $off
     */
    private static function parameters(array $coordination = [], float $repeatLogRatio = 0.0, array $off = [], int $version = GroupPredictionModel::MODEL_VERSION): GroupModelParameters
    {
        $quantile = [-0.2, -0.1, 0.1, 0.2];
        $quantiles = ['first' => $quantile, 'repeat' => $quantile, 'own' => $quantile, 'none' => $quantile, 'some' => $quantile, 'all' => $quantile, 'first_known' => $quantile];

        return new GroupModelParameters($version, self::TAU, $off, $coordination, 3.0, 1.0, null, 5.0, [], [], [], $repeatLogRatio, [], $quantiles, [], ['2' => $quantile]);
    }

    private static function normal(): float
    {
        $u = max(1e-12, mt_rand() / mt_getrandmax());
        $v = mt_rand() / mt_getrandmax();

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function correlation(array $a, array $b): float
    {
        $n = count($a);
        $meanA = array_sum($a) / $n;
        $meanB = array_sum($b) / $n;
        $covariance = 0.0;
        $varianceA = 0.0;
        $varianceB = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $covariance += ($a[$i] - $meanA) * ($b[$i] - $meanB);
            $varianceA += ($a[$i] - $meanA) ** 2;
            $varianceB += ($b[$i] - $meanB) ** 2;
        }

        return $covariance / sqrt($varianceA * $varianceB);
    }
}
