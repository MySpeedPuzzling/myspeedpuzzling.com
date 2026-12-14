<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\AppAnalytics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use SpeedPuzzling\Web\Services\AppAnalytics\StoreLinks;
use SpeedPuzzling\Web\Value\AppLinkSource;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Component\Clock\MockClock;

final class StoreLinksTest extends TestCase
{
    public function testEachStoreGetsThePlaceOfTheLinkAsItsCampaign(): void
    {
        $links = new StoreLinks('6700000001', '123456', 'com.example.app');

        self::assertSame('https://apps.apple.com/app/id6700000001?pt=123456&ct=newsletter&mt=8', $links->forDevice(ClientDevice::WebIos, AppLinkSource::Newsletter));
        self::assertSame(
            'https://play.google.com/store/apps/details?id=com.example.app&referrer=utm_source%3Dmyspeedpuzzling%26utm_medium%3Dlink%26utm_campaign%3Dnewsletter',
            $links->forDevice(ClientDevice::WebAndroid, AppLinkSource::Newsletter),
        );
        self::assertNull($links->forDevice(ClientDevice::WebComputer, AppLinkSource::Newsletter));
        self::assertSame('https://apps.apple.com/app/id6700000001?ct=qr&mt=8', new StoreLinks('6700000001', '', '')->appStore(AppLinkSource::Qr));
        self::assertNull(new StoreLinks('', '', '')->googlePlay(AppLinkSource::Qr));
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
    public function testTheAppsArePublicFromTheirLaunchDayOn(string $setting, bool $public): void
    {
        self::assertSame($public, new AppLaunch(new MockClock('2027-01-12 00:00:01', 'UTC'), $setting)->isPublic());
    }
}
