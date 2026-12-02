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
}
