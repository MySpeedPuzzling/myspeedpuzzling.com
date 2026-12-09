<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\UsState;

/**
 * docs/features/us-states.md - the 50 states and DC as ISO 3166-2 codes, only together with the US
 */
final class UsStateTest extends TestCase
{
    public function testFiftyStatesAndDc(): void
    {
        self::assertCount(51, UsState::cases());
        self::assertCount(51, UsState::choices());
        self::assertSame('US-DC', UsState::choices()['District of Columbia']);
    }

    public function testEveryCodeSpelling(): void
    {
        foreach (['US-WI', 'us-wi', 'WI', 'wi', ' wi '] as $code) {
            self::assertSame(UsState::WI, UsState::fromCode($code), $code);
        }

        foreach (['', 'XX', 'US-XX', 'CA-ON', null, 42] as $code) {
            self::assertNull(UsState::fromCode($code));
        }
    }

    public function testOnlyWithTheUs(): void
    {
        self::assertSame(UsState::CO, UsState::forCountry('us', 'US-CO'));
        self::assertSame(UsState::CO, UsState::forCountry('US', 'co'));
        self::assertNull(UsState::forCountry('ca', 'US-CO'));
        self::assertNull(UsState::forCountry(null, 'US-CO'));
    }

    public function testLabelsAndCodes(): void
    {
        self::assertSame('Wisconsin', UsState::WI->label());
        self::assertSame('WI', UsState::WI->shortCode());
        self::assertSame('wi', UsState::WI->urlCode());
    }
}
