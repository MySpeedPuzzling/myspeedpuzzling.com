<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\OwnRecordFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\OwnRecordInputs;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use SpeedPuzzling\Web\Value\OwnRecordPart;
use SpeedPuzzling\Web\Value\OwnRecordRow;
use SpeedPuzzling\Web\Value\OwnResult;
use SpeedPuzzling\Web\Value\PiecesGroup;

/**
 * v12's own definitions (README "Candidate v12"): what it knows about a player, how it moves a prediction, what the fit
 * learns.
 */
final class OwnRecordTest extends TestCase
{
    private const float DAY = 86400.0;

    public function testOnlyWhatWasKnownThenCounts(): void
    {
        $result = static fn (int $seconds, float $solved, null|float $tracked = null): null|OwnResult => OwnResult::of($seconds, 3000, 2000, 4500, PiecesGroup::FiveHundred, $solved * self::DAY, ($tracked ?? $solved) * self::DAY);
        $results = array_values(array_filter([$result(3100, 1), $result(3200, 2, 9), $result(3300, 5), $result(3400, 5, 6), $result(3500, 7)]));
        $seen = static fn (float $solved, float $tracked): array => array_map(static fn (OwnResult $known): int => (int) round(3000 * exp($known->miss)), OwnRecord::known($results, $solved * self::DAY, $tracked * self::DAY));

        self::assertSame([3400, 3300, 3100], $seen(6, 6), 'Newest first, the one recorded on day 9 is not known yet');
        self::assertSame([3300, 3100], $seen(5, 6), 'Never itself nor its twin of the same moment');
        self::assertSame([3500, 3400, 3300, 3200, 3100], $seen(10, 10));
        self::assertSame([], $seen(1, 1));

        $activity = array_merge(...array_map(static fn (OwnResult $one): array => [$one->solved, $one->tracked], $results));
        self::assertSame([[5, 6], [5, 5], [1, 1]], OwnRecord::knownDays($activity, 6 * self::DAY, 6 * self::DAY), 'The same rule for the days');
    }

    /**
     * Nothing to measure against is left out, never a miss of 0.
     */
    #[TestWith([0, 3000, 2000, 4000])]
    #[TestWith([3000, null, null, null])]
    #[TestWith([3000, 3000, null, null])]
    #[TestWith([3000, 3000, 3000, 3000])]
    public function testAResultWithoutAPredictionIsNoMiss(int $seconds, null|int $predicted, null|int $low80, null|int $high80): void
    {
        self::assertNull(OwnResult::of($seconds, $predicted, $low80, $high80, PiecesGroup::FiveHundred, 0.0, 0.0));
    }

    public function testTheBreakGrowsWithTheDaysAndFadesWithTheResultsAfterIt(): void
    {
        $inputs = static fn (array $days, int $day): OwnRecordInputs => OwnRecord::inputs([], PiecesGroup::FiveHundred, array_map(static fn (int $solved): array => [$solved, $solved], array_values(array_filter($days, is_int(...)))), $day);

        self::assertNull($inputs([], 100)->awayDays, 'Nothing before: no break');
        self::assertSame(0.0, $inputs([], 100)->away);
        self::assertSame(0.0, $inputs([95, 94], 100)->away, 'Within a week');
        $month = $inputs([60, 59], 100);
        self::assertSame(40, $month->awayDays);
        self::assertGreaterThan(0.5, $month->away);
        self::assertGreaterThan($month->away, $inputs([10], 100)->away);
        self::assertSame(40, $inputs([100, 100, 60], 100)->awayDays, 'Another puzzle on the day of the return ends nothing: the day counts');

        // Back after 80 days: each result since makes it fade, after some five of them little is left
        $fading = array_map(static fn (int $since): float => $inputs([...array_reverse(range(101, 100 + $since)), 20], 101 + $since)->returning, [1, 2, 3, 5, 8]);
        $sorted = $fading;
        rsort($sorted);
        self::assertSame($sorted, $fading);
        self::assertLessThan(0.45 * $fading[0], $fading[3]);
        self::assertLessThan(0.25 * $fading[0], $fading[4]);
    }

    /**
     * Old solves recorded lately are far apart on the calendar, not breaks: the player was here to record them.
     */
    public function testRecordingAnOldSolveIsNoBreak(): void
    {
        $inputs = static fn (array $days): OwnRecordInputs => OwnRecord::inputs([], PiecesGroup::FiveHundred, array_values(array_filter($days, static fn (mixed $one): bool => is_array($one) && array_is_list($one) && count($one) === 2)), 1000);

        // A new member logs their solves of the last years, then today's
        $new = $inputs([[900, 1000], [500, 1000], [100, 1000]]);
        self::assertSame([0, 0.0, 0.0], [$new->awayDays, $new->away, $new->returning]);
        // The same member 40 days later: 40 days, not since their last old solve
        self::assertSame(40, $inputs([[860, 960], [500, 960], [100, 960]])->awayDays);
        // An old solve behind newer ones still shows when the player was here
        self::assertSame(35, $inputs([[900, 900], [300, 965]])->awayDays);
        // A real break between results recorded as they happened stays one, before this solve and before the last results
        self::assertSame(90, $inputs([[910, 910], [905, 906]])->awayDays);
        self::assertGreaterThan(0.5, $inputs([[999, 999], [998, 998], [900, 901]])->returning);
        self::assertSame(0.0, $inputs([[999, 999], [998, 998], [900, 990]])->returning);
    }

    /**
     * A fit that cannot be right says why - and what is stored never takes an end past the bounds of the width.
     */
    public function testAnUnsoundFitSaysSo(): void
    {
        $part = static fn (float $constant, bool $converged = true): OwnRecordPart => new OwnRecordPart([], ['intercept' => 9.0], [1.0, $constant, 1.0, 1.0], $converged);

        self::assertNull($part(1.0)->problem());
        self::assertNull($part(0.8)->problem());
        self::assertNull($part(1.25)->problem());
        self::assertSame('the width did not converge', $part(1.0, false)->problem());

        foreach ([0.79, 1.26, -1.0, NAN, INF] as $constant) {
            self::assertStringStartsWith('calibration', (string) $part($constant)->problem());
        }

        $base = new TimePredictionResult(3000, 2700, 3300, 1.0, true, range80LowSeconds: 2500, range80HighSeconds: 3600);
        $moved = $part(1.25)->apply($base, new OwnRecordInputs(), 10);
        self::assertSame((int) round(3000 * (2700 / 3000) ** OwnRecordPart::WIDTH_MAX), $moved->rangeLowSeconds, 'The factor is at its bound already: the calibration adds nothing');
        self::assertSame((int) round(3000 * (3600 / 3000) ** OwnRecordPart::WIDTH_MAX), $moved->range80HighSeconds);
    }

    public function testAnUnusualFirstTryNeverGetsANarrowerRange(): void
    {
        $part = new OwnRecordPart([], ['intercept' => -0.3], [0.95, 1.0, 1.0, 1.05]);
        $base = static fn (int $solvers, float $difficulty): TimePredictionResult => new TimePredictionResult(3000, 2600, 3500, $difficulty, false, range80LowSeconds: 2200, range80HighSeconds: 4100, kIndices: $solvers);
        $width = static fn (TimePredictionResult $result): float => log(($result->range80HighSeconds ?? 0) / ($result->range80LowSeconds ?? 1));

        self::assertLessThan($width($base(20, 1.0)), $width($part->apply($base(20, 1.0), new OwnRecordInputs(), null)));
        self::assertEqualsWithDelta($width($base(4, 1.0)), $width($part->apply($base(4, 1.0), new OwnRecordInputs(), null)), 0.001, 'Few solvers');
        self::assertEqualsWithDelta($width($base(20, 1.3)), $width($part->apply($base(20, 1.3), new OwnRecordInputs(), null)), 0.001, 'Very hard');
        // A wider one stays wider, and the centre of a first try never moves
        $wider = new OwnRecordPart(['intercept' => 0.5], ['intercept' => 0.3], [1.0, 1.0, 1.0, 1.0])->apply($base(4, 1.3), new OwnRecordInputs(), null);
        self::assertGreaterThan($width($base(4, 1.3)), $width($wider));
        self::assertSame(3000, $wider->predictedSeconds);
    }

    public function testTheFactorIsBoundedAndTheEndsStayInOrder(): void
    {
        $base = new TimePredictionResult(3000, 2990, 3010, 1.0, true, range80LowSeconds: 2985, range80HighSeconds: 3015);

        foreach ([-9.0, -0.4, 0.0, 0.4, 9.0] as $intercept) {
            $part = new OwnRecordPart(['intercept' => $intercept / 10], ['intercept' => $intercept], [0.9, 1.1, 1.1, 0.9]);
            self::assertGreaterThanOrEqual(OwnRecordPart::WIDTH_MIN, $part->factor(new OwnRecordInputs()));
            self::assertLessThanOrEqual(OwnRecordPart::WIDTH_MAX, $part->factor(new OwnRecordInputs()));
            $moved = $part->apply($base, new OwnRecordInputs(), 40);
            $ends = [$moved->range80LowSeconds, $moved->rangeLowSeconds, $moved->predictedSeconds, $moved->rangeHighSeconds, $moved->range80HighSeconds];
            $sorted = $ends;
            sort($sorted);
            self::assertSame($sorted, $ends);
        }
    }

    /**
     * Players with a lasting habit of their own (20 % slower or faster than predicted, some steady, some not): the fit finds
     * it, learns nothing from the solves after its window, and too few rows give no model.
     */
    public function testTheFitLearnsAPlayersHabit(): void
    {
        $rows = [];

        foreach (range(0, 29) as $player) {
            $habit = $player % 2 === 0 ? 0.18 : -0.18;
            $noise = $player % 3 === 0 ? 0.25 : 0.06;

            foreach (range(1, 60) as $solve) {
                $solved = $solve * 5 * self::DAY;
                $seconds = (int) round(3000 * exp($habit + $noise * sin($player * 7.3 + $solve * 2.1)));
                $rows[] = new OwnRecordRow('p' . $player, $solved, $solved, $seconds, 3000, 2300, 2650, 3400, 3900, PiecesGroup::FiveHundred, $solve % 2 === 0 ? 20 : 90, 12, 1.0);
            }
        }

        $fit = static fn (float $until): null|OwnRecordPart => new OwnRecordFitter()->fit(OwnRecordFitter::withInputs($rows, []), 0.0, $until, CandidateFeatures::kept(), true);
        $part = $fit(301 * self::DAY);
        self::assertNotNull($part);
        self::assertGreaterThan(0.6, $part->centre['own']);
        self::assertGreaterThan(0.6, $part->centre['own_long']);
        self::assertGreaterThan(0.0, $part->width['record'], 'An unsteady player gets a wider range');
        self::assertNull($fit(20 * self::DAY), 'Too few solves');
        self::assertTrue($part->converged);

        // What was recorded after the end of the window was not known at it, however early it was solved
        $late = [];

        foreach ($rows as $row) {
            $late[] = $row;
            $late[] = new OwnRecordRow($row->player, $row->solved, 400 * self::DAY, 9000, 3000, 2300, 2650, 3400, 3900, PiecesGroup::FiveHundred, $row->gapDays, 12, 1.0);
        }

        self::assertEquals($part, new OwnRecordFitter()->fit(OwnRecordFitter::withInputs($late, []), 0.0, 301 * self::DAY, CandidateFeatures::kept(), true));
        self::assertEquals($part, OwnRecordPart::fromArray((array) json_decode((string) json_encode($part->toArray(), JSON_PRESERVE_ZERO_FRACTION), true)));
        self::assertNull(OwnRecordModel::fromArray(['first_try' => $part->toArray()]), 'All or nothing');
    }
}
