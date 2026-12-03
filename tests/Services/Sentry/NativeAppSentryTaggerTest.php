<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use PHPUnit\Framework\TestCase;
use Sentry\Event;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\Sentry\NativeAppSentryTagger;

final class NativeAppSentryTaggerTest extends TestCase
{
    public function testAnAppRequestIsTaggedWithPlatformAndVersion(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://myspeedpuzzling.com/en/hub', 'headers' => [
            'User-Agent' => ['Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state]'],
        ]]);

        $tags = (new NativeAppSentryTagger())->tag($event)->getTags();

        self::assertSame('ios', $tags['app.platform'] ?? null);
        self::assertSame('1.0.0', $tags['app.version'] ?? null);
        // A build before the build token: no app.build tag
        self::assertArrayNotHasKey('app.build', $tags);
    }

    public function testTheBuildNumberIsItsOwnTag(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['headers' => [
            'user-agent' => 'MySpeedPuzzling Android/1.0.0; build/1123; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8 Build/AP3A.241005.015; wv)',
        ]]);

        $tags = (new NativeAppSentryTagger())->tag($event)->getTags();

        self::assertSame('android', $tags['app.platform'] ?? null);
        self::assertSame('1.0.0', $tags['app.version'] ?? null);
        self::assertSame('1123', $tags['app.build'] ?? null);
    }

    public function testAnAndroidShellWithoutOurPrefixHasAnUnknownVersion(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['headers' => ['user-agent' => 'Hotwire Native Android; Turbo Native Android; bridge-components: []']]);

        $tags = (new NativeAppSentryTagger())->tag($event)->getTags();

        self::assertSame('android', $tags['app.platform'] ?? null);
        self::assertSame('unknown', $tags['app.version'] ?? null);
    }

    public function testWebAndRequestlessEventsStayUntagged(): void
    {
        $web = Event::createEvent();
        $web->setRequest(['headers' => ['user-agent' => 'Mozilla/5.0 (Macintosh) Safari/604.1']]);
        self::assertSame([], (new NativeAppSentryTagger())->tag($web)->getTags());

        self::assertSame([], (new NativeAppSentryTagger())->tag(Event::createEvent())->getTags());
    }

    public function testTheVersionIsReadFromOurPrefixOnly(): void
    {
        self::assertSame('1.2.3', PlatformDetector::appVersion('MySpeedPuzzling Android/1.2.3; Hotwire Native Android;'));
        self::assertSame('1.0.0', PlatformDetector::appVersion('x MySpeedPuzzling iOS/1.0.0;'));
        self::assertNull(PlatformDetector::appVersion('MySpeedPuzzling iOS; Hotwire Native iOS'));
        self::assertNull(PlatformDetector::appVersion('Mozilla/5.0 Safari'));
    }

    public function testTheBuildIsReadFromTheTokenRightAfterOurPrefixOnly(): void
    {
        self::assertSame('1116', PlatformDetector::appBuild('x MySpeedPuzzling iOS/1.0.0; build/1116; Hotwire Native iOS;'));
        self::assertSame('1.0.0 (1116)', PlatformDetector::appVersionWithBuild('x MySpeedPuzzling iOS/1.0.0; build/1116; Hotwire Native iOS;'));
        self::assertSame('1.0.0', PlatformDetector::appVersionWithBuild('MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS;'));
        self::assertNull(PlatformDetector::appVersionWithBuild('Mozilla/5.0 Safari'));
        // An Android WebView's own "Build/…" never counts, nor a token elsewhere, nor a non-numeric one
        self::assertNull(PlatformDetector::appBuild('MySpeedPuzzling Android/1.0.0; Hotwire Native Android; Mozilla/5.0 (Linux; Android 15; Pixel 8 Build/AP3A.241005.015; wv)'));
        self::assertNull(PlatformDetector::appBuild('Mozilla/5.0 build/1116; Hotwire Native iOS;'));
        self::assertNull(PlatformDetector::appBuild('MySpeedPuzzling iOS/1.0.0; build/12a; Hotwire Native iOS;'));
        self::assertNull(PlatformDetector::appBuild('MySpeedPuzzling iOS; build/1116;'));
    }
}
