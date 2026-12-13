<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\Platform;

final class ClientDeviceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ClientDevice, Platform}>
     */
    public static function userAgents(): iterable
    {
        yield 'iOS app' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1421; Hotwire Native iOS;', ClientDevice::IosApp, Platform::Ios];
        yield 'Android app' => ['MySpeedPuzzling Android/1.0.0; build/1421; Hotwire Native Android; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)', ClientDevice::AndroidApp, Platform::Android];
        yield 'Safari on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 Version/18.5 Mobile/15E148 Safari/604.1', ClientDevice::WebIos, Platform::Web];
        yield 'Chrome on Android' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36', ClientDevice::WebAndroid, Platform::Web];
        yield 'Chrome on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36', ClientDevice::WebComputer, Platform::Web];
        yield 'nothing' => ['', ClientDevice::WebComputer, Platform::Web];
    }

    #[DataProvider('userAgents')]
    public function testReadsTheDevice(string $userAgent, ClientDevice $device, Platform $platform): void
    {
        self::assertSame($device, ClientDevice::fromUserAgent($userAgent));
        self::assertSame($platform, $device->platform());
    }
}
