<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PredictionTrackRecord;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionZoneBarFactory;
use SpeedPuzzling\Web\Value\PredictionRecordDot;
use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\PredictionZones;

/**
 * The dots inside the recap card's "Why?" (docs/features/insights/prediction-feel.md, decision 14).
 */
final class PredictionTrackRecordTest extends TestCase
{
    // Minutes of a 53-58 min prediction, wider range 50-62: Wow, Great, in the range (twice), after it, long
    private const int WOW = 48;
    private const int GREAT = 51;
    private const int INSIDE = 55;
    private const int WITHIN = 60;
    private const int LONG = 70;

    public function testEveryTimeIsADotOverItsOwnZone(): void
    {
        $record = PredictionTrackRecord::of(self::times([self::INSIDE, self::WOW, self::GREAT, self::WITHIN, self::LONG, ...array_fill(0, 5, self::INSIDE)]));

        self::assertNotNull($record);
        self::assertSame([10, 2, 6, 2, 8], [$record->count(), $record->faster, $record->inside, $record->longer, $record->inRangeOrFaster()]);
        self::assertTrue($record->countsInTitle());
        self::assertSame(6, $record->height);

        // Oldest first: this solve comes last, on top of its column
        $dots = $record->dots;
        self::assertSame([...array_fill(0, 9, false), true], array_map(static fn (PredictionRecordDot $dot): bool => $dot->current, $dots));
        self::assertSame(5, $dots[9]->row);
        self::assertSame($dots[0]->left, $dots[9]->left);

        // Newest first: in the range, Wow, Great, after the range, long - each between the lines of its zone on the bar
        $segments = PredictionZoneBarFactory::withoutNumbers()->segments;

        foreach ([9 => 2, 8 => 0, 7 => 1, 6 => 3, 5 => 4] as $index => $segment) {
            self::assertGreaterThan($segments[$segment]->left, $dots[$index]->left);
            self::assertLessThan($segments[$segment]->left + $segments[$segment]->width, $dots[$index]->left);
            self::assertSame($segment > 2, $dots[$index]->longer);
        }

        self::assertSame(100.0, $segments[4]->left + $segments[4]->width);
    }

    public function testTheCountIsInTheTitleOnlyFromTwoThirdsOnAndNothingShowsUnderHalf(): void
    {
        $of = static fn (int $good, int $long): null|PredictionTrackRecord => PredictionTrackRecord::of(self::times([...array_fill(0, $good, self::INSIDE), ...array_fill(0, $long, self::LONG)]));

        self::assertTrue($of(20, 10)?->countsInTitle());
        self::assertFalse($of(19, 11)?->countsInTitle());
        self::assertFalse($of(15, 15)?->countsInTitle());
        self::assertNull($of(14, 16));
        self::assertNull($of(9, 0), 'too few');
        self::assertNull(PredictionTrackRecord::of([]));
        self::assertSame(30, $of(40, 10)?->count(), 'only the last 30');
    }

    public function testAPredictionWithoutTheWiderRangeHasItsPlaceToo(): void
    {
        $times = array_map(static fn (int $minutes): array => [
            'seconds' => $minutes * 60,
            'zones' => PredictionZones::of(PredictionWindow::rounded(3180, 3480, 3300), null),
        ], [self::WOW, self::WITHIN, ...array_fill(0, 8, self::INSIDE)]);

        $record = PredictionTrackRecord::of($times);

        self::assertSame([1, 8, 1], [$record?->faster, $record?->inside, $record?->longer]);
    }

    /**
     * @param list<int> $minutes
     *
     * @return list<array{seconds: int, zones: PredictionZones}>
     */
    private static function times(array $minutes): array
    {
        $zones = PredictionZones::of(PredictionWindow::rounded(3180, 3480, 3300), PredictionWindow::rounded(3000, 3720, 3300));

        return array_map(static fn (int $minute): array => ['seconds' => $minute * 60, 'zones' => $zones], $minutes);
    }
}
