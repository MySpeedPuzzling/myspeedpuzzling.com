<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\UsState;
use SpeedPuzzling\Web\Value\UsStateFromLocation;

/**
 * docs/features/us-states.md "Backfill" - only an unambiguous end of the location text names the state
 */
final class UsStateFromLocationTest extends TestCase
{
    /**
     * @return iterable<string, array{null|string, null|UsState}>
     */
    public static function provideLocations(): iterable
    {
        yield 'code' => ['Madison, WI', UsState::WI];
        yield 'lower-case code' => ['Madison, wi', UsState::WI];
        yield 'full name' => ['Denver, Colorado', UsState::CO];
        yield 'venue, city, state' => ['Copper Kettle Brewing, Millbrook, NY', UsState::NY];
        yield 'with USA' => ['Austin, TX, USA', UsState::TX];
        yield 'with United States' => ['Austin, Texas, United States', UsState::TX];
        yield 'with ZIP' => ['Madison, WI 53703', UsState::WI];
        yield 'with ZIP+4 and USA' => ['Madison, WI 53703-1234, USA', UsState::WI];
        yield 'two words' => ['Charlotte, North Carolina', UsState::NC];
        yield 'DC' => ['Washington, DC', UsState::DC];
        yield 'trailing dot' => ['Madison, WI.', UsState::WI];
        yield 'no comma' => ['Madison WI', null];
        yield 'city only' => ['Lakeside', null];
        yield 'state as a city part' => ['Wisconsin Dells', null];
        yield 'not a state' => ['Toronto, ON', null];
        yield 'a country' => ['Prague, Czechia', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'only USA' => ['USA', null];
    }

    #[DataProvider('provideLocations')]
    public function testParse(null|string $location, null|UsState $expected): void
    {
        self::assertSame($expected, UsStateFromLocation::parse($location));
    }
}
