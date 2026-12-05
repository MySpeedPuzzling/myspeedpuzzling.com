<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Twig\EventsSearchTwigExtension;
use SpeedPuzzling\Web\Value\EventsTextQuery;
use SpeedPuzzling\Web\Value\SearchText;

final class EventsTextQueryTest extends TestCase
{
    public function testEveryTypedWordMustBeInTheText(): void
    {
        $text = SearchText::fold('Riverbend Spring Open · Riverbend, United States');

        self::assertTrue(EventsTextQuery::fromUserInput('riverbend open')->matches($text));
        self::assertTrue(EventsTextQuery::fromUserInput('  RIVER  spri ')->matches($text));
        self::assertFalse(EventsTextQuery::fromUserInput('riverbend winter')->matches($text));
    }

    public function testTheTypedTextIsFoldedLikeTheIndex(): void
    {
        self::assertTrue(EventsTextQuery::fromUserInput('Łódź')->matches(SearchText::fold('Puzzle Cup Lodz')));
        self::assertTrue(EventsTextQuery::fromUserInput("o'neil")->matches(SearchText::fold('Oneil Puzzle Night')));
    }

    public function testAbbreviationsFindTheirFullNames(): void
    {
        $text = SearchText::fold('World Jigsaw Puzzle Championship 2026');

        self::assertTrue(EventsTextQuery::fromUserInput('wjpc 2026')->matches($text));
        self::assertFalse(EventsTextQuery::fromUserInput('ejpc')->matches($text));
    }

    public function testNothingTypedIsEmptyAndMatchesEverything(): void
    {
        $query = EventsTextQuery::fromUserInput("  \u{200B} ");

        self::assertTrue($query->isEmpty());
        self::assertTrue($query->matches('anything'));
    }

    /**
     * The events page's `?q=` (EventsSearchTwigExtension) reads the same rule
     */
    public function testTheEventsPageSearchUsesTheSameRule(): void
    {
        $index = [
            ['id' => 0, 'x' => SearchText::fold('World Jigsaw Puzzle Championship Paris')],
            ['id' => 1, 'x' => SearchText::fold('Riverbend Spring Open')],
            ['id' => 2, 'x' => 'not folded? FINE'],
        ];

        $extension = new EventsSearchTwigExtension();

        self::assertSame([0], $extension->searchIds($index, 'wjpc paris'));
        self::assertSame([1], $extension->searchIds($index, 'spring'));
        self::assertNull($extension->searchIds($index, '   '));
    }
}
