<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use SpeedPuzzling\Web\Services\PlatformDetector;

/**
 * Which app sent the request behind an event (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP14): tags
 * `app.platform` (ios / android), `app.version` (from `MySpeedPuzzling iOS/1.0.0;`) and, when the shell sends it,
 * `app.build` (from `; build/1116;`), so a broken route in one app version shows up as such. Read from the event's own request headers, never from a service property: in worker mode a
 * value kept between requests would tag the next visitor's events. A web request gets no tag.
 *
 * Runs in `before_send` and `before_send_transaction` (SentryBeforeSend).
 */
final readonly class NativeAppSentryTagger
{
    public function tag(Event $event): Event
    {
        $userAgent = self::userAgent($event->getRequest());

        if ($userAgent === null) {
            return $event;
        }

        $platform = PlatformDetector::fromUserAgent($userAgent);

        if ($platform->isNativeApp() === false) {
            return $event;
        }

        $event->setTag('app.platform', $platform->value);
        $event->setTag('app.version', PlatformDetector::appVersion($userAgent) ?? 'unknown');

        $build = PlatformDetector::appBuild($userAgent);

        if ($build !== null) {
            $event->setTag('app.build', $build);
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $request
     */
    private static function userAgent(array $request): null|string
    {
        $headers = $request['headers'] ?? null;

        if (!is_array($headers)) {
            return null;
        }

        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === 'user-agent') {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }
}
