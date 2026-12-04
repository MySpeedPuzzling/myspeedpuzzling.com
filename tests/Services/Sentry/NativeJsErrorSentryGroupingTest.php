<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use PHPUnit\Framework\TestCase;
use Sentry\Event;
use SpeedPuzzling\Web\Services\Sentry\NativeJsErrorSentryGrouping;
use SpeedPuzzling\Web\Services\Sentry\OwnFieldsSentryScrubber;

final class NativeJsErrorSentryGroupingTest extends TestCase
{
    public function testAnAppJsErrorIsGroupedByItsFingerprintWithoutTheBeaconsBody(): void
    {
        $event = Event::createEvent();
        $event->setLogger('monolog.native_app');
        $event->setExtra(['monolog.context' => ['fingerprint' => ['native-js-error', 'TypeError: x', 'app.js']]]);
        $event->setRequest(['url' => 'https://myspeedpuzzling.com/native/js-error', 'method' => 'POST', 'data' => ['path' => '/en/reset/secret-token']]);

        $event = new NativeJsErrorSentryGrouping()->apply($event);

        self::assertSame(['native-js-error', 'TypeError: x', 'app.js'], $event->getFingerprint());
        self::assertSame(OwnFieldsSentryScrubber::WITHHELD, $event->getRequest()['data'] ?? null);
    }

    public function testOtherEventsStayAsTheyAre(): void
    {
        $event = Event::createEvent();
        $event->setLogger('monolog.app');
        $event->setExtra(['monolog.context' => ['fingerprint' => ['something']]]);
        $event->setRequest(['url' => 'https://myspeedpuzzling.com/en/add-time', 'data' => ['x' => 'y']]);

        $event = new NativeJsErrorSentryGrouping()->apply($event);

        self::assertSame([], $event->getFingerprint());
        self::assertSame(['x' => 'y'], $event->getRequest()['data'] ?? null);
    }
}
