<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Group;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupCorrectionFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupModelRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSet;
use SpeedPuzzling\Web\Value\GroupCorrection;
use SpeedPuzzling\Web\Value\GroupCorrectionInputs;
use SpeedPuzzling\Web\Value\GroupModelParameters;

/**
 * Model v3 (docs/features/pair-team-predictions/README.md "Model v3"): v2's centre × e^(correction) - the term math,
 * the fit recovering planted terms and offsets, the switches, v3 using nothing later, and v2 left exactly as it was.
 */
final class GroupCorrectionTest extends TestCase
{
    private const float DAY = 86400.0;
    private const float START = 1_700_000_000.0;
    private const float TAU = 0.5;

    /** @var array<int, GroupModelParameters> the synthetic set's fits by version - built once per class */
    private static array $fits = [];
    private static null|GroupResultSet $set = null;

    public function testTheShiftAddsEveryTermAndTheBrandSizeOffset(): void
    {
        $inputs = new GroupCorrectionInputs(
            members: 4,
            guests: 1,
            first: true,
            competition: true,
            k: 0,
            imageLog: 0.2,
            logDifficulty: 0.1,
            pieces: 1000,
            soloMin: 0,
            soloMax: 99,
            soloNone: 1,
            teamResidual: -0.05,
            experience: 30,
            daysSinceTeam: 200.0,
            brandId: 'brand-a',
        );
        $terms = GroupCorrection::terms($inputs);

        self::assertSame(array_keys(GroupCorrection::TERMS), array_keys($terms));
        self::assertEqualsWithDelta(log(100), $terms['solo_max'], 1e-12);
        self::assertSame(0.0, $terms['solo_min']);
        self::assertSame(0.0, $terms['repeat']);
        self::assertSame(1.0, $terms['together'], 'Capped at 20 results');
        self::assertSame(1.0, $terms['long_break']);
        self::assertEqualsWithDelta(0.1, $terms['difficulty_x_four'], 1e-12);
        self::assertSame(0.0, $terms['difficulty_x_three']);
        self::assertSame(1.0, $terms['guests_x_first']);
        self::assertEqualsWithDelta(log(1000), $terms['pieces_x_four'], 1e-12);
        self::assertSame(1.0, $terms['unrated']);
        self::assertSame('brand-a|4', GroupCorrection::offsetKey($inputs));

        $correction = new GroupCorrection(
            [GroupCorrection::INTERCEPT => 0.01, 'guests' => 0.03, 'solo_max' => -0.004, 'event_x_four' => 0.02],
            ['brand-a|4' => -0.015, 'brand-a|2' => 0.5],
        );

        self::assertEqualsWithDelta(0.01 + 0.03 - 0.004 * log(100) + 0.02 - 0.015, $correction->shift($inputs), 1e-12);

        $noBrand = new GroupCorrectionInputs(2, 0, false, false, 9, null, 0.0, 500, 5, 5, 0, 0.0, 0, null, null);
        self::assertNull(GroupCorrection::offsetKey($noBrand));
        self::assertEqualsWithDelta(0.01 - 0.004 * log(6), $correction->shift($noBrand), 1e-12);

        $back = GroupCorrection::fromArray(json_decode((string) json_encode($correction->toArray()), true));
        self::assertNotNull($back);
        self::assertEqualsWithDelta($correction->shift($inputs), $back->shift($inputs), 1e-12);
        self::assertNull(GroupCorrection::fromArray(null));

        // A repeat after the line-up's own earlier time stays v2's
        self::assertFalse(GroupPredictionModel::corrects(GroupReplay::KIND_OWN));
        self::assertTrue(GroupPredictionModel::corrects(GroupReplay::KIND_FIRST));
        self::assertTrue(GroupPredictionModel::corrects(GroupReplay::KIND_REPEAT));
        self::assertFalse(GroupPredictionModel::corrects(null));
    }

    public function testTheFitRecoversPlantedTermsAndOffsets(): void
    {
        mt_srand(7);
        $terms = ['guests', 'solo_max'];
        $design = [];
        $residuals = [];
        $groups = [];
        $solved = [];

        for ($n = 0; $n < 6000; $n++) {
            $guests = mt_rand(0, 2);
            $soloMax = log(1 + mt_rand(0, 500));
            $group = ['a|2', 'b|2', 'a|3', null][$n % 4];
            $offset = $group !== null ? ['a|2' => 0.06, 'b|2' => -0.04, 'a|3' => 0.0][$group] : 0.0;
            $noise = 0.05 * self::normal();
            // A few wild results the Huber fit must shrug off
            $outlier = $n % 97 === 0 ? 0.9 : 0.0;
            $design[] = [1.0, (float) $guests, $soloMax];
            $residuals[] = 0.02 + 0.05 * $guests - 0.01 * $soloMax + $offset + $noise + $outlier;
            $groups[] = $group;
            $solved[] = self::START + $n * 600.0;
        }

        $correction = (new GroupCorrectionFitter())->fit($terms, $design, $residuals, $groups, $solved, true);

        self::assertNotNull($correction);
        self::assertEqualsWithDelta(0.05, $correction->coefficients['guests'], 0.005);
        self::assertEqualsWithDelta(-0.01, $correction->coefficients['solo_max'], 0.003);
        self::assertEqualsWithDelta(0.06, ($correction->coefficients[GroupCorrection::INTERCEPT] + $correction->offsets['a|2']) - 0.02, 0.012);
        self::assertGreaterThan($correction->offsets['b|2'] ?? 0.0, $correction->offsets['a|2']);
        self::assertContains($correction->summary['correction_offset_kappa'], array_map('floatval', GroupCorrectionFitter::KAPPA_GRID));

        $withoutOffsets = (new GroupCorrectionFitter())->fit($terms, $design, $residuals, $groups, $solved, false);
        self::assertNotNull($withoutOffsets);
        self::assertSame([], $withoutOffsets->offsets);

        self::assertNull((new GroupCorrectionFitter())->fit($terms, array_slice($design, 0, 100), array_slice($residuals, 0, 100), array_slice($groups, 0, 100), array_slice($solved, 0, 100), true), 'Too few residuals: v3 = v2');
    }

    /**
     * Results where a member had solved more alone are faster than v2's rule knows (the planted effect - it varies from
     * result to result, so no synergy absorbs it) - v3 learns it from v2's residuals before the cut and beats v2 after
     * it; its centre is v2's moved by the stored correction, exactly where v2 has one.
     */
    public function testVersionThreeCorrectsVersionTwoOutOfPeriod(): void
    {
        $set = self::synthetic();
        $cut = self::START + 480 * self::DAY;
        $model = new GroupPredictionModel();
        $v2 = self::fitted(2);
        $v3 = self::fitted(3);

        self::assertNull($v2->correction);
        self::assertNotNull($v3->correction);
        self::assertEqualsWithDelta(-0.04, $v3->correction->coefficients['solo_max'] ?? 0.0, 0.015, 'The planted solo-volume effect is found');

        $replay2 = $model->replay($set, $v2);
        $replay3 = $model->replay($set, $v3);
        [$error2, $error3, $n] = [0.0, 0.0, 0];

        foreach ($model->correctionInputs($set, $model->replay($set, $v2, withWindows: false)) as $i => $inputs) {
            self::assertEqualsWithDelta((float) $replay2->centre[$i] + $v3->correction->shift($inputs), $replay3->centre[$i], 1e-9);
        }

        for ($i = 0; $i < $set->count(); $i++) {
            self::assertSame($replay2->centre[$i] === null, $replay3->centre[$i] === null, 'v3 predicts exactly what v2 predicts');

            if ($replay2->centre[$i] === null || $set->solved[$i] < $cut) {
                continue;
            }

            $y = log($set->seconds[$i]);
            $error2 += abs($y - $replay2->centre[$i]);
            $error3 += abs($y - (float) $replay3->centre[$i]);
            $n++;
        }

        self::assertGreaterThan(200, $n);
        self::assertLessThan(0.95 * $error2, $error3, 'v3 beats v2 by more than 5 % out of period');

        // The same v3 built on top of the v2 fit the daily job already made
        $fromV2 = $model->correctFrom($set, $cut, $v2, self::everyV3Part());
        self::assertSame(3, $fromV2->modelVersion);
        self::assertEquals($v3->correction->toArray(), $fromV2->correction?->toArray());
        self::assertEquals($v3->quantiles, $fromV2->quantiles);

        // Survives the fit JSON
        $back = GroupModelParameters::fromArray(self::decoded($v3->toArray()));
        self::assertEquals($v3->correction->toArray(), $back->correction?->toArray());
        self::assertNull(GroupModelParameters::fromArray(self::decoded($v2->toArray()))->correction);
    }

    public function testEachPartSwitchesItsTermsOff(): void
    {
        $set = self::synthetic();
        $cut = self::START + 480 * self::DAY;
        $model = new GroupPredictionModel();

        $v3 = $model->correctFrom($set, $cut, self::fitted(2), [...self::everyV3Part(), GroupModelParameters::PART_CORRECTION_VOLUME, GroupModelParameters::PART_CORRECTION_BRAND]);
        self::assertNotNull($v3->correction);
        self::assertArrayNotHasKey('solo_max', $v3->correction->coefficients);
        self::assertArrayHasKey('guests', $v3->correction->coefficients);
        self::assertSame([], $v3->correction->offsets);

        // Every term part off: no correction, v3's predictions are v2's
        $v3None = $model->correctFrom($set, $cut, self::fitted(2), [...self::everyV3Part(), ...GroupModelParameters::V3_TERM_PARTS, GroupModelParameters::PART_CORRECTION_BRAND, GroupModelParameters::PART_CORRECTION_WINDOWS]);
        $v2 = self::fitted(2);
        self::assertNull($v3None->correction);
        self::assertSame($model->replay($set, $v2)->centre, $model->replay($set, $v3None)->centre);

        // The window switch: off = v2's scale and quantiles around the moved centre
        $v2Windows = $model->correctFrom($set, $cut, self::fitted(2), [...self::everyV3Part(), GroupModelParameters::PART_CORRECTION_WINDOWS]);
        self::assertEquals($v2->quantiles, $v2Windows->quantiles);
        self::assertEquals($v2->scaleFactors, $v2Windows->scaleFactors);

        // A v2 fit never has v3's parts on
        foreach (GroupModelParameters::V3_PARTS as $part) {
            self::assertFalse($v2->isOn($part), $part);
            self::assertFalse(GroupModelParameters::fromArray(['model_version' => 2, 'off' => []])->isOn($part), $part);
        }
    }

    /**
     * v3's own inputs never change v2: the same set with and without the brand / solo columns replays v2 bit for bit;
     * and v3 sees nothing from the cut on.
     */
    public function testVersionTwoIsUntouchedAndVersionThreeUsesNothingLater(): void
    {
        $set = self::synthetic();
        $cut = self::START + 480 * self::DAY;
        $model = new GroupPredictionModel();

        $bare = clone $set;
        $bare->brand = [];
        $bare->brandIds = [];
        $bare->soloMin = [];
        $bare->soloMax = [];
        $bare->soloNone = [];
        $v2 = self::fitted(2);
        self::assertEquals($v2->toArray(), $model->fit($bare, $cut, self::TAU, GroupModelRecalculator::partsOff(2), 2)->toArray());
        self::assertSame($model->replay($set, $v2)->centre, $model->replay($bare, $v2)->centre);
        self::assertSame($model->replay($set, $v2)->window, $model->replay($bare, $v2)->window);

        $v3 = self::fitted(3);
        $changed = clone $set;
        $changed->seconds = array_map(static fn (int $seconds, float $solved): int => $solved >= $cut ? 3 * $seconds : $seconds, $set->seconds, $set->solved);
        $changed->soloMax = array_map(static fn (int $solo, float $solved): int => $solved >= $cut ? 5000 : $solo, $set->soloMax, $set->solved);
        self::assertEquals($v3->toArray(), $model->fit($changed, $cut, self::TAU, self::everyV3Part(), 3)->toArray(), 'Nothing from the cut on is fitted');

        $before = $model->replay($set, $v3);
        $after = $model->replay($changed, $v3);

        for ($i = 0; $i < $set->count(); $i++) {
            if ($set->solved[$i] < $cut) {
                self::assertSame($before->centre[$i], $after->centre[$i], "Result {$i} before the cut is predicted as before");
            }
        }
    }

    /**
     * Pairs and teams of three, some with a guest, brands with a small offset, and a member's solo volume that makes a
     * result faster (−0.04 per ln(1 + solo results), varying per result), over two years.
     */
    /**
     * @param array<string, mixed> $data
     * @return array<mixed>
     */
    private static function decoded(array $data): array
    {
        $decoded = json_decode((string) json_encode($data), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function fitted(int $version): GroupModelParameters
    {
        return self::$fits[$version] ??= (new GroupPredictionModel())->fit(self::synthetic(), self::START + 480 * self::DAY, self::TAU, $version >= 3 ? self::everyV3Part() : GroupModelRecalculator::partsOff($version), $version);
    }

    /**
     * v2's killed parts off, every v3 part on (the daily job also switches V3_KILLED_PARTS off - the switches are tested here)
     *
     * @return list<string>
     */
    private static function everyV3Part(): array
    {
        return GroupPredictionModel::KILLED_PARTS;
    }

    private static function synthetic(): GroupResultSet
    {
        if (self::$set !== null) {
            return clone self::$set;
        }

        mt_srand(11);
        $results = [];

        for ($team = 0; $team < 120; $team++) {
            $members = $team % 3 === 0 ? 3 : 2;
            $guests = $team % 4 === 0 ? 1 : 0;
            $pace = 2500 + 1500 * mt_rand() / mt_getrandmax();
            $synergy = 0.08 * self::normal();

            for ($r = 0; $r < 20; $r++) {
                $day = 730 * mt_rand() / mt_getrandmax();
                $score = exp(0.2 * self::normal());
                $brand = mt_rand(0, 3);
                $known = $members - $guests;
                $solo = mt_rand(0, 2000);
                $logSeconds = log(1.2) + log($score) + log($pace / $members) + $synergy + 0.12 * $guests - 0.04 * log(1 + $solo + 50) + [0.0, 0.03, -0.03, 0.0][$brand] + 0.08 * self::normal();
                $results[] = [$team, $team * 1000 + $r, (int) round(exp($logSeconds)), $day, $known / $pace, $score, $members, $guests, $brand, $solo, mt_rand(0, 2000)];
            }
        }

        usort($results, static fn (array $a, array $b): int => $a[3] <=> $b[3]);
        $set = new GroupResultSet();
        $set->brandIds = ['brand-0', 'brand-1', 'brand-2', 'brand-3'];

        foreach ($results as [$team, $puzzle, $seconds, $day, $rate, $score, $members, $guests, $brand, $solo, $soloMin]) {
            $players = [];

            for ($m = 0; $m < $members - $guests; $m++) {
                $players[] = 3 * $team + $m;
            }

            $set->memberStart[] = count($set->memberPlayers);
            array_push($set->memberPlayers, ...$players);
            $set->id[] = 'time-' . count($set->id);
            $set->team[] = $team;
            $set->puzzle[] = $puzzle;
            $set->pieces[] = 500;
            $set->seconds[] = max(1, $seconds);
            $set->solved[] = self::START + $day * self::DAY;
            $set->tracked[] = self::START + $day * self::DAY;
            $set->first[] = true;
            $set->competition[] = false;
            $set->members[] = $members;
            $set->knowers[] = 0;
            $set->unknown[] = $guests;
            $set->rate[] = $rate;
            $set->rateWithoutDrift[] = $rate;
            $set->k[] = 20;
            $set->sumLog[] = 0.0;
            $set->score[] = $score;
            $set->imageLog[] = null;
            $set->notPredictable[] = 0;
            $set->fingerprint[] = md5((string) count($set->id));
            $set->brand[] = $brand;
            $set->soloMin[] = $soloMin;
            $set->soloMax[] = $solo + 50;
            $set->soloNone[] = 0;
        }

        self::$set = $set;

        return clone $set;
    }

    private static function normal(): float
    {
        $u = max(1e-12, mt_rand() / mt_getrandmax());
        $v = mt_rand() / mt_getrandmax();

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }
}
