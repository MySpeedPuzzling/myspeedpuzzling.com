<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Recap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RecapBoardColumn;
use SpeedPuzzling\Web\Services\Recap\RecapFieldBuilder;

final class RecapFieldBuilderTest extends TestCase
{
    /**
     * @param non-empty-list<int> $times
     */
    #[DataProvider('provideBoards')]
    public function testEverybodyIsADotOrLaterAndThePlayerStandsOnTheLine(array $times, int $own): void
    {
        sort($times);
        $field = RecapFieldBuilder::build($times, $own);

        self::assertNotNull($field);
        $shown = array_sum(array_map(static fn (RecapBoardColumn $column): int => $column->players, $field->columns));
        self::assertSame(count($times), $shown + $field->later);
        self::assertCount(1, array_filter($field->columns, static fn (RecapBoardColumn $column): bool => $column->hasPlayer));
        self::assertLessThanOrEqual(RecapFieldBuilder::COLUMNS, count($field->columns));
        self::assertLessThanOrEqual(RecapFieldBuilder::MAX_ROWS, $field->rows);
        self::assertGreaterThan(0, $field->own);
        self::assertLessThan(100, $field->own);

        foreach ($field->columns as $column) {
            if ($column->hasPlayer) {
                self::assertGreaterThan(0, $column->players);
                self::assertLessThanOrEqual($own + 1, $column->fromSeconds);
                self::assertGreaterThanOrEqual($own - 1, $column->toSeconds);
            }
        }
    }

    /**
     * @return iterable<string, array{non-empty-list<int>, int}>
     */
    public static function provideBoards(): iterable
    {
        yield 'five with the same time' => [array_fill(0, 5, 1000), 1000];
        yield 'a small one' => [[900, 1000, 1100, 1500, 4000, 2000, 1300], 1100];
        yield 'the player is the slowest by far' => [[900, 1000, 1100, 1200, 90000], 90000];
        yield 'the player is the fastest' => [range(1000, 5000, 10), 1000];
        yield 'two thousand in a few minutes' => [array_map(static fn (int $i): int => 3000 + $i % 200, range(1, 1939)), 3100];
        yield 'seconds' => [[1, 2, 3, 4, 5], 1];
    }

    public function testTheSlowestFewAreANumberAndTheHoursAreReadable(): void
    {
        $times = [...range(2400, 2400 + 95 * 30, 30), 20000, 30000, 40000, 50000];
        $field = RecapFieldBuilder::build($times, 3000);

        self::assertNotNull($field);
        self::assertGreaterThanOrEqual(4, $field->later);
        self::assertSame([3000, 3600, 4200, 4800], array_column($field->ticks, 'seconds'), 'round minutes only');
        self::assertSame(1, $field->playersPerDot);
    }

    public function testFourPeopleAreNoChart(): void
    {
        self::assertNull(RecapFieldBuilder::build([1, 2, 3, 4], 1));
    }
}
