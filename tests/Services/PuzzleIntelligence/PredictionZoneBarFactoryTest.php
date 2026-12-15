<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionZoneBarFactory;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\PredictionZones;

/**
 * The friendly zones and their bar (docs/features/insights/prediction-feel.md): the lines come from the two shown ranges,
 * the dot always sits in the zone the words name, and lines that meet after rounding leave a zone out.
 */
final class PredictionZoneBarFactoryTest extends TestCase
{
    public function testALineBelongsToTheCalmerSide(): void
    {
        $zones = PredictionZones::of(PredictionWindow::rounded(3420, 3840), PredictionWindow::rounded(3180, 4080));

        self::assertSame(PredictionZone::Wow, $zones->zoneOf(3179));
        self::assertSame(PredictionZone::Great, $zones->zoneOf(3180));
        self::assertSame(PredictionZone::Great, $zones->zoneOf(3419));
        self::assertSame(PredictionZone::Pace, $zones->zoneOf(3420));
        self::assertSame(PredictionZone::Pace, $zones->zoneOf(3840));
        self::assertSame(PredictionZone::Within, $zones->zoneOf(3841));
        self::assertSame(PredictionZone::Within, $zones->zoneOf(4080));
        self::assertSame(PredictionZone::Long, $zones->zoneOf(4081));
    }

    /**
     * Lines that meet after rounding never make one second a Wow or "took longer" (decision 12)
     */
    public function testMeetingLinesLeaveTheFarZoneOut(): void
    {
        $zones = PredictionZones::of(PredictionWindow::rounded(240, 300), PredictionWindow::rounded(240, 300));

        self::assertSame(PredictionZone::Great, $zones->zoneOf(239));
        self::assertSame(PredictionZone::Great, $zones->zoneOf(60));
        self::assertSame(PredictionZone::Within, $zones->zoneOf(301));
        self::assertSame(PredictionZone::Within, $zones->zoneOf(900));
        self::assertNull($zones->wowUnder);
        self::assertNull($zones->withinUntil);
        self::assertSame([240, 300], [$zones->outerRange()?->lowSeconds, $zones->outerRange()?->highSeconds]);
        self::assertNull(PredictionZones::of(PredictionWindow::rounded(240, 300), null)->outerRange(), 'No wider range, nothing to stretch');
    }

    /**
     * One card, one style: the range, the lines in words and the minutes under the bar
     */
    public function testACardNeverMixesMinutesAndHours(): void
    {
        $formatter = new PredictionWindowFormatter(new PuzzlingTimeFormatter());
        $say = static fn (PredictionZones $zones): array => [
            $formatter->range($zones->window, PredictionWindowFormatter::inMinutes($zones)),
            $formatter->compact($zones->window, $zones),
            $formatter->limit($zones->lines()[0], $zones),
            implode(' ', $formatter->labels($zones)),
        ];

        self::assertSame(['61–69 min', '61–69 min', '58 min', '58 61 69 75 min'], $say(PredictionZones::of(PredictionWindow::rounded(3660, 4140), PredictionWindow::rounded(3480, 4500))));
        self::assertSame(['1h 18min – 1h 28min', '1:18–1:28 h', '1h 13min', '1:13 1:18 1:28 1:32 h'], $say(PredictionZones::of(PredictionWindow::rounded(4680, 5280), PredictionWindow::rounded(4380, 5520))));
        self::assertSame(['50s – 1min 10s', '0:50–1:10 min', '40s', '0:40 0:50 1:10 1:20 min'], $say(PredictionZones::of(PredictionWindow::rounded(50, 70), PredictionWindow::rounded(40, 80))));
        self::assertSame(['50min – 1h 10min', '0:50–1:10 h', '40min', '0:40 0:50 1:10 1:40 h'], $say(PredictionZones::of(PredictionWindow::rounded(3000, 4200), PredictionWindow::rounded(2400, 6000))));
    }

    /**
     * @return iterable<string, array{PredictionWindow, null|PredictionWindow, list<string>, list<null|string>}>
     */
    public static function predictions(): iterable
    {
        yield 'both ranges' => [PredictionWindow::rounded(3420, 3840), PredictionWindow::rounded(3180, 4080), ['wow', 'great', 'pace', 'within', 'long'], ['53', '57', '64', '68 min', null]];
        yield 'no whole range (models before v3)' => [PredictionWindow::rounded(1860, 2160), null, ['great', 'pace', 'long'], ['31', '36 min', null]];
        yield 'both ends meet' => [PredictionWindow::rounded(1860, 2160), PredictionWindow::rounded(1900, 2100), ['great', 'pace', 'within'], ['31', '36 min', null]];
        yield 'fast ends meet' => [PredictionWindow::rounded(1860, 2160), PredictionWindow::rounded(1860, 2400), ['great', 'pace', 'within', 'long'], ['31', '36', '40 min', null]];
        yield 'slow ends meet' => [PredictionWindow::rounded(1860, 2160), PredictionWindow::rounded(1680, 2160), ['wow', 'great', 'pace', 'within'], ['28', '31', '36 min', null]];
        yield 'over 90 min' => [PredictionWindow::rounded(6660, 7500), PredictionWindow::rounded(6000, 7800), ['wow', 'great', 'pace', 'within', 'long'], ['1:40', '1:51', '2:05', '2:10 h', null]];
    }

    /**
     * @param list<string> $expectedZones
     * @param list<null|string> $expectedLabels
     */
    #[DataProvider('predictions')]
    public function testTheBarFillsTheWidthAndTheDotSitsInItsZone(PredictionWindow $window, null|PredictionWindow $range80, array $expectedZones, array $expectedLabels): void
    {
        $factory = new PredictionZoneBarFactory(new PredictionWindowFormatter(new PuzzlingTimeFormatter()));
        $zones = PredictionZones::of($window, $range80);
        $bar = $factory->create($zones);

        self::assertNull($bar->dot, 'Nothing solved yet');
        self::assertSame($zones->wowUnder === null, $bar->fastLimit === null);
        self::assertSame($zones->withinUntil === null, $bar->slowLimit === null);
        self::assertSame(PredictionZone::Pace, $bar->box()->zone);
        self::assertGreaterThanOrEqual(45.9, $bar->box()->width, 'room for "1:50–2:02 h" on the smallest phone');
        self::assertSame($expectedZones, array_map(static fn ($segment): string => $segment->zone->value, $bar->segments));
        self::assertSame($expectedLabels, array_map(static fn ($segment): null|string => $segment->endLabel, $bar->segments));
        self::assertEqualsWithDelta(100.0, array_sum(array_map(static fn ($segment): float => $segment->width, $bar->segments)), 0.05);

        $previousDot = 0.0;

        for ($time = 10; $time < 20000; $time += 10) {
            $drawn = $factory->create($zones, $time);
            $zone = $zones->zoneOf($time);
            $segment = array_values(array_filter($drawn->segments, static fn ($segment): bool => $segment->zone === $zone))[0] ?? null;

            self::assertNotNull($segment);
            self::assertNotNull($drawn->dot);
            self::assertGreaterThanOrEqual($segment->left - 0.01, $drawn->dot, "{$time} s");
            self::assertLessThanOrEqual($segment->end() + 0.01, $drawn->dot, "{$time} s");
            self::assertGreaterThanOrEqual($previousDot, $drawn->dot, 'A slower time never moves the dot to the left');
            self::assertSame($zone->isOnPaceOrFaster(), $drawn->dotIsOnPaceOrFaster);
            $previousDot = $drawn->dot;
        }

        self::assertSame(PredictionZoneBarFactory::DOT_MAX, $previousDot);
    }
}
