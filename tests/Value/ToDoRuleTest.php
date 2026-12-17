<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\SolveOfPuzzle;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\ToDoRule;

/**
 * Which solve finishes a puzzle on a To do list (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)").
 * The puzzle waits since Wednesday 2026-06-10 15:00 UTC everywhere.
 */
final class ToDoRuleTest extends TestCase
{
    private const string SINCE = '2026-06-10 15:00:00';

    #[DataProvider('solves')]
    public function testASolveFinishesWhatWaitedForIt(bool $finishes, null|string $solved, string $logged, null|string $timezone = 'UTC', DatePrecision $precision = DatePrecision::Day, string $since = self::SINCE): void
    {
        $solve = new SolveOfPuzzle(
            resultId: 'result',
            puzzleId: 'puzzle',
            finishedAt: $solved !== null ? new DateTimeImmutable($solved) : null,
            precision: $precision,
            trackedAt: new DateTimeImmutable($logged),
        );

        self::assertSame($finishes, ToDoRule::isFinishedBy($solve, new DateTimeImmutable($since), $timezone));
    }

    /**
     * @return iterable<string, array{0: bool, 1: null|string, 2: string, 3?: null|string, 4?: DatePrecision, 5?: string}>
     */
    public static function solves(): iterable
    {
        yield 'solved the next day' => [true, '2026-06-11', '2026-06-11 09:00:00'];
        yield 'solved today after it was listed' => [true, '2026-06-10', '2026-06-10 18:00:00'];
        yield 'solved and logged this morning, then listed for a rematch' => [false, '2026-06-10', '2026-06-10 11:00:00'];
        yield 'an old result typed in or imported later' => [false, '2026-06-09', '2026-07-01 10:00:00'];
        yield 'no date, logged after' => [true, null, '2026-06-10 15:00:01'];
        yield 'no date, logged before' => [false, null, '2026-06-10 14:00:00'];
        // The first day of the month or year is stored
        yield 'known to its month only, the same month' => [true, '2026-06-01', '2026-06-20 10:00:00', 'UTC', DatePrecision::Month];
        yield 'known to its month only, the month before' => [false, '2026-05-01', '2026-06-20 10:00:00', 'UTC', DatePrecision::Month];
        yield 'known to its year only, the same year' => [true, '2026-01-01', '2026-06-20 10:00:00', 'UTC', DatePrecision::Year];
        yield 'known to its year only, logged before the list' => [false, '2026-01-01', '2026-03-01 10:00:00', 'UTC', DatePrecision::Year];
        // 03:00 UTC on the 11th is still the evening of the 10th in Chicago
        yield 'the same evening far in the west' => [true, '2026-06-10', '2026-06-11 04:00:00', 'America/Chicago', DatePrecision::Day, '2026-06-11 03:00:00'];
        yield 'that evening without a known zone' => [true, '2026-06-10', '2026-06-11 04:00:00', null, DatePrecision::Day, '2026-06-11 03:00:00'];
        yield 'two days before without a known zone' => [false, '2026-06-09', '2026-06-11 04:00:00', null, DatePrecision::Day, '2026-06-11 03:00:00'];
        // 22:00 UTC on the 10th is the morning of the 11th in Tokyo
        yield 'the day before in the east' => [false, '2026-06-10', '2026-06-11 04:00:00', 'Asia/Tokyo', DatePrecision::Day, '2026-06-10 22:00:00'];
    }
}
