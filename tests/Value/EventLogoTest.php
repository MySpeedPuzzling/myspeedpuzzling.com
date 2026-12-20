<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\EventLogoSource;

final class EventLogoTest extends TestCase
{
    public function testTheOwnLogoWinsThenTheSeriesThenTheOrganization(): void
    {
        self::assertEquals(new EventLogo('own.png', EventLogoSource::Own), EventLogo::of('own.png', 'series.png', 'org.png'));
        self::assertEquals(new EventLogo('series.png', EventLogoSource::Series), EventLogo::of(null, 'series.png', 'org.png'));
        self::assertEquals(new EventLogo('org.png', EventLogoSource::Organization), EventLogo::of('', null, 'org.png'));
        self::assertNull(EventLogo::of(null, '', null));

        self::assertEquals(new EventLogo('org.png', EventLogoSource::Organization), EventLogo::ofSeries(null, 'org.png'));
        self::assertEquals(new EventLogo('series.png', EventLogoSource::Series), EventLogo::ofSeries('series.png', 'org.png'));
    }

    public function testARowWithoutALogoHasNone(): void
    {
        self::assertNull(EventLogo::fromRow(null, null));
        self::assertEquals(new EventLogo('a.png', EventLogoSource::Series), EventLogo::fromRow('a.png', 'series'));
    }

    public function testTheSqlInheritsOnlyFromAPubliclyVisibleOrganization(): void
    {
        $sql = EventLogo::sql('c', 'cs', 'logo_o');

        self::assertStringContainsString("NULLIF(c.logo, '')", $sql);
        self::assertStringContainsString("NULLIF(cs.logo, '')", $sql);
        self::assertStringContainsString('logo_o.is_draft = false', $sql);
        self::assertStringContainsString('logo_o.approved_at IS NOT NULL', $sql);
        self::assertStringNotContainsString(' o.', $sql);
    }
}
