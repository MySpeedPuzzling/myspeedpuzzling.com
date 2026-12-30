<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\EventWizard;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\SameEventCandidate;
use SpeedPuzzling\Web\Services\EventWizard\SameEventRule;
use SpeedPuzzling\Web\Value\EventWizard\TypedEvent;

/**
 * What "Is it one of these?" takes for the same event (creation-wizard.md "The same event twice"). The behaviour with made-up
 * names - not the list of words that do not count.
 */
final class SameEventRuleTest extends TestCase
{
    private const string DAY = '2027-05-15';

    #[DataProvider('provideEventsOfOthers')]
    public function testAnEventOfSomebodyElse(bool $expected, string $typed, string $typedPlace, string $name, string $place, string $day = self::DAY, null|string $seriesName = null): void
    {
        self::assertSame($expected, SameEventRule::mayBeTheSame(
            self::typed($typed, $typedPlace),
            self::candidate($name, place: $place, day: $day, seriesName: $seriesName),
        ));
    }

    /**
     * @return iterable<string, array{0: bool, 1: string, 2: string, 3: string, 4: string, 5?: string, 6?: string}>
     */
    public static function provideEventsOfOthers(): iterable
    {
        yield 'the same words, another order and year' => [true, 'Lakeside Championship 2027', 'Lakeside', 'Puzzle Championship of Lakeside', 'Lakeside'];
        yield 'accents and capitals do not matter' => [true, 'Žluťásek cup', 'Lhota', 'ZLUTASEK Puzzle Cup', 'Lhota'];
        yield 'a day or two apart' => [true, 'Lakeside Championship', 'Lakeside', 'Lakeside Championship', 'Lakeside', '2027-05-17'];
        yield 'half of the own words, the same place' => [true, 'Lakeside Hedgehog Championship', 'Fernwood', 'Hedgehog Open', 'Town hall, Fernwood'];
        yield 'less than half of the own words' => [false, 'Lakeside Hedgehog Lantern Championship', 'Fernwood', 'Hedgehog Open', 'Fernwood'];
        yield 'one own word, two different places' => [false, 'Hedgehog Showdown', 'Fernwood', 'Lakeside Showdown', 'Lakeside'];
        yield 'one own word, a place not known' => [true, 'Hedgehog Championship', '', 'Hedgehog Open', 'Lakeside'];
        yield 'two own words, the place written differently' => [true, 'Hedgehog Lantern Championship', 'Great hall', 'Hedgehog Lantern Open', 'Fernwood'];
        yield 'only common words in common' => [false, 'Lakeside Puzzle Championship', 'Lakeside', 'Fernwood Puzzle Championship', 'Lakeside'];
        yield 'who plays is no word of its own' => [false, 'Lakeside Brewing - Teams', 'Lakeside', 'Fernwood Brewing - Teams', 'Fernwood'];
        yield 'a part of a word is not the word' => [false, 'Lake Championship', 'Fernwood', 'Lakeside Championship', 'Fernwood'];
        yield 'nothing but the same place' => [false, 'Lantern Championship', 'Fernwood', 'Hedgehog Open', 'Fernwood'];
        yield 'the word stands in the name of its series' => [true, 'Hedgehog Evening', 'Fernwood', 'May 2027', 'Fernwood', self::DAY, 'Hedgehog Puzzle Nights'];

        yield 'only common words: the same day and place' => [true, 'Puzzle Championship', 'Fernwood', 'Speed Puzzle Open', 'Library, Fernwood'];
        yield 'only common words: another day' => [false, 'Puzzle Championship', 'Fernwood', 'Speed Puzzle Open', 'Fernwood', '2027-05-16'];
        yield 'only common words: another place' => [false, 'Puzzle Championship', 'Fernwood', 'Puzzle Championship', 'Lakeside'];
        yield 'only common words: a place not known' => [false, 'Puzzle Championship', '', 'Puzzle Championship', 'Lakeside'];
        yield 'nothing but a number' => [false, '2027', 'Fernwood', 'Hedgehog Open', 'Lakeside'];

        yield 'a language written without spaces' => [true, '湖畔杯2027', '', '湖畔杯 2026', ''];
    }

    public function testOnesOwnEventOnlyOnTheSameDayWithTheSameFullName(): void
    {
        $typed = self::typed('Hedgehog Evening - Pairs 2027', 'Fernwood');

        self::assertTrue(SameEventRule::mayBeTheSame($typed, self::candidate('Hedgehog evening – pairs', isOwn: true)));
        self::assertFalse(SameEventRule::mayBeTheSame($typed, self::candidate('Hedgehog Evening - Teams 2027', isOwn: true)), 'Two events of one day.');
        self::assertFalse(SameEventRule::mayBeTheSame($typed, self::candidate('Hedgehog Evening - Pairs', day: '2027-05-16', isOwn: true)), 'The next evening.');
    }

    public function testASeriesWithoutADateNeedsEveryOwnWord(): void
    {
        $series = self::candidate('Lakeside Hedgehog Championship 2027', isSeries: true);

        self::assertTrue(SameEventRule::mayBeTheSame(self::typed('Lakeside Hedgehog Championship 2028', 'Fernwood'), $series));
        self::assertTrue(SameEventRule::mayBeTheSame(self::typed('Hedgehog Open', 'Fernwood'), $series));
        self::assertFalse(SameEventRule::mayBeTheSame(self::typed('Hedgehog Lantern Open', 'Fernwood'), $series));
        self::assertFalse(SameEventRule::mayBeTheSame(self::typed('Puzzle Championship', 'Lakeside'), $series), 'No word of its own.');
    }

    public function testTheSeriesFirstThenTheMostWordsInCommon(): void
    {
        self::assertSame(['series', 'both', 'half'], array_column(SameEventRule::matching(self::typed('Hedgehog Lantern Open', 'Fernwood'), [
            self::candidate('Hedgehog Open', id: 'half'),
            self::candidate('Hedgehog Lantern Cup', id: 'both', day: '2027-05-17'),
            self::candidate('Hedgehog Lantern Nights', id: 'series', isSeries: true),
        ]), 'id'));
    }

    public function testThreeAtMostThoseAlikeInTheOrderGiven(): void
    {
        $candidates = array_map(static fn (int $number): SameEventCandidate => self::candidate('Hedgehog Open ' . $number, id: 'event-' . $number), range(1, 5));

        self::assertSame(['event-1', 'event-2', 'event-3'], array_column(SameEventRule::matching(self::typed('Hedgehog Open', ''), [self::candidate('Lantern Cup'), ...$candidates]), 'id'));
    }

    private static function typed(string $name, string $place): TypedEvent
    {
        return new TypedEvent(name: $name, day: new DateTimeImmutable(self::DAY), isOnline: false, countryCode: 'cz', location: $place);
    }

    private static function candidate(string $name, string $id = 'event', string $place = 'Fernwood', string $day = self::DAY, null|string $seriesName = null, bool $isSeries = false, bool $isOwn = false): SameEventCandidate
    {
        return new SameEventCandidate(
            id: $id,
            name: $name,
            shortcut: null,
            isSeries: $isSeries,
            seriesName: $seriesName,
            seriesShortcut: null,
            slug: null,
            dateFrom: $isSeries ? null : new DateTimeImmutable($day),
            location: $place,
            countryCode: null,
            isOnline: false,
            isPublic: true,
            isOwn: $isOwn,
        );
    }
}
