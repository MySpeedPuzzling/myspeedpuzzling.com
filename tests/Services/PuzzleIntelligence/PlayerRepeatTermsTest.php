<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerRepeatTerms;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RepeatResiduals;
use SpeedPuzzling\Web\Value\PredictionInputSolve;

/**
 * v10's player terms (README "Candidate v10"): the reconstruction's one pass, the live readers' statics and the fit's
 * accumulator agree; strictly before, 60 days counts as long, only the last 20 residuals for the bias.
 */
final class PlayerRepeatTermsTest extends TestCase
{
    private const float DAY = 86400.0;

    public function testTheTermsBeforeEverySolve(): void
    {
        $solves = [
            self::solve('a1', 'a', 0, 1000),
            // 59 days later: not a long break
            self::solve('a2', 'a', 59, 900, stored: 1000),
            // 60 days after a2: long
            self::solve('a3', 'a', 119, 1300, stored: 1000),
            // An unboxed solve of b sets no "previous solve" and has no residual
            self::solve('b1', 'b', 120, 1000),
            self::solve('b2', 'b', 200, 3000, stored: 1000, qualifying: false),
            self::solve('b3', 'b', 300, 1100, stored: 1000),
            // A repeat without a stored personal prediction between two with one
            self::solve('b4', 'b', 400, 1100),
            // Two solves of the very same moment do not see each other
            self::solve('b5', 'b', 500, 1200, stored: 1000),
            self::solve('c1', 'c', 500, 800, tracked: 501 * self::DAY),
        ];

        $terms = PlayerRepeatTerms::beforeEverySolve($solves);
        $clip = static fn (float $r): float => max(-1.0, min(1.0, $r));

        self::assertSame([0.0, 0.0], $terms['a2']);
        $r2 = log(0.9);
        self::assertSame([$r2 / 6, 0.0], $terms['a3']);
        $r3 = log(1.3);
        self::assertSame([($r2 + $r3) / 7, $r3 / 6], $terms['b1']);
        // b3 came 180 days after b1 (b2 is not qualifying - it is no "previous solve")
        $r5 = log(1.1);
        self::assertSame([($r2 + $r3 + $r5) / 8, ($r3 + $r5) / 7], $terms['b4']);
        self::assertSame($terms['b4'], $terms['b5']);
        // c1 is solved at b5's moment but tracked later: b5 counts (100 days after b4, long)
        $r6 = log(1.2);
        self::assertSame([($r2 + $r3 + $r5 + $r6) / 9, ($r3 + $r5 + $r6) / 8], $terms['c1']);

        // The live readers' statics on the same residuals
        self::assertSame($terms['c1'][0], PlayerRepeatTerms::bias(array_map($clip, RepeatResiduals::beforeEverySolve($solves)['c1'])));
        self::assertSame($terms['c1'][1], PlayerRepeatTerms::longMissFromJson(json_encode([[1300, 1000], [1100, 1000], [1200, 1000]], JSON_THROW_ON_ERROR)));
        self::assertSame(0.0, PlayerRepeatTerms::longMissFromJson(null), 'No long breaks yet');
        self::assertNull(PlayerRepeatTerms::longMissFromJson(12), 'Not the column');
    }

    public function testTheBiasReadsTheLast20ClippedResiduals(): void
    {
        $solves = [self::solve('first', 'p', 0, 1000)];

        for ($i = 1; $i <= 25; $i++) {
            // Each a repeat a day apart - the first five three times as slow (clipped at +1)
            $solves[] = self::solve('r' . $i, 'p', $i, $i <= 5 ? 3000 : 900, stored: 1000);
        }

        $solves[] = self::solve('target', 'p', 30, 1000);
        $terms = PlayerRepeatTerms::beforeEverySolve($solves);

        self::assertEqualsWithDelta(20 * log(0.9) / 25, $terms['target'][0], 1e-12);
        self::assertSame(0.0, $terms['target'][1]);

        $residuals = array_map(static fn (int $i): float => $i <= 5 ? log(3.0) : log(0.9), range(1, 25));
        self::assertSame($terms['target'][0], PlayerRepeatTerms::bias($residuals));
        self::assertSame(PlayerRepeatTerms::bias([1.0, 1.0]), PlayerRepeatTerms::bias([5.0, 1.0]), 'A mistyped time is clipped at ±1');
    }

    private static function solve(string $id, string $puzzle, float $day, int $seconds, null|int $stored = null, bool $qualifying = true, null|float $tracked = null): PredictionInputSolve
    {
        return new PredictionInputSolve($id, $puzzle, 500, $seconds, false, $qualifying, $day * self::DAY, $tracked ?? $day * self::DAY, $stored);
    }
}
