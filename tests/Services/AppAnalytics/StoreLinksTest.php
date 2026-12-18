<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\AppAnalytics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use SpeedPuzzling\Web\Services\AppAnalytics\StoreLinks;
use SpeedPuzzling\Web\Value\AppLinkSource;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\Clock\MockClock;

final class StoreLinksTest extends TestCase
{
    public function testEachStoreGetsThePlaceOfTheLinkAsItsCampaign(): void
    {
        $links = new StoreLinks(self::launched(), '6700000001', '123456', 'com.example.app');

        self::assertSame('https://apps.apple.com/app/id6700000001?pt=123456&ct=newsletter&mt=8', $links->forDevice(ClientDevice::WebIos, AppLinkSource::Newsletter));
        self::assertSame(
            'https://play.google.com/store/apps/details?id=com.example.app&referrer=utm_source%3Dmyspeedpuzzling%26utm_medium%3Dlink%26utm_campaign%3Dnewsletter',
            $links->forDevice(ClientDevice::WebAndroid, AppLinkSource::Newsletter),
        );
        self::assertNull($links->forDevice(ClientDevice::WebComputer, AppLinkSource::Newsletter));
        self::assertSame('https://apps.apple.com/app/id6700000001?ct=qr&mt=8', new StoreLinks(self::launched(), '6700000001', '', '')->appStore(AppLinkSource::Qr));
        self::assertNull(new StoreLinks(self::launched(), '', '', '')->googlePlay(AppLinkSource::Qr));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function launchDays(): iterable
    {
        yield 'not set' => ['', false];
        yield 'today' => ['2027-01-12', true];
        yield 'tomorrow' => ['2027-01-13', false];
        yield 'no such day' => ['2026-02-31', false];
        yield 'a typo' => ['yes', false];
    }

    #[DataProvider('launchDays')]
    public function testAnAppIsPublicFromItsLaunchDayOn(string $setting, bool $public): void
    {
        $clock = new MockClock('2027-01-12 00:00:01', 'UTC');

        $iosOnly = new AppLaunch($clock, $setting, '');
        self::assertSame($public, $iosOnly->isPublic(Platform::Ios));
        self::assertFalse($iosOnly->isPublic(Platform::Android));
        self::assertSame($public, $iosOnly->firstDay() !== null);

        self::assertSame($public, new AppLaunch($clock, '', $setting)->isPublic(Platform::Android));
    }

    public function testTheStatisticsStartWithTheFirstApp(): void
    {
        $clock = new MockClock('2027-01-12 00:00:01', 'UTC');

        self::assertSame('2026-12-15', new AppLaunch($clock, '2026-12-15', '2027-01-12')->firstDay()?->format('Y-m-d'));
        self::assertSame('2026-12-15', new AppLaunch($clock, '2027-01-12', '2026-12-15')->firstDay()?->format('Y-m-d'));
        self::assertNull(new AppLaunch($clock, '', '')->firstDay());
    }

    public function testNoLinkToAStoreWithoutTheApp(): void
    {
        $links = new StoreLinks(new AppLaunch(new MockClock('2027-01-12', 'UTC'), '2026-12-15', ''), '6700000001', '', 'com.example.app');

        self::assertNotNull($links->appStore(AppLinkSource::Qr));
        self::assertNull($links->googlePlay(AppLinkSource::Qr));
        self::assertSame('https://apps.apple.com/app/id6700000001', $links->appStorePage());
        self::assertNull($links->googlePlayPage());
    }

    public function testTheStorePagesCarryNoCampaign(): void
    {
        $links = new StoreLinks(self::launched(), '6700000001', '123456', 'com.example.app');

        self::assertSame('https://apps.apple.com/app/id6700000001', $links->appStorePage());
        self::assertSame('https://play.google.com/store/apps/details?id=com.example.app', $links->googlePlayPage());
        self::assertNull(new StoreLinks(self::launched(), '', '', '')->appStorePage());
        self::assertSame('6700000001', $links->appStoreAppId());
        self::assertNull(new StoreLinks(self::launched(), '', '', '')->appStoreAppId());
    }

    private static function launched(): AppLaunch
    {
        return new AppLaunch(new MockClock('2027-01-12', 'UTC'), '2027-01-12', '2027-01-12');
    }
}
