<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;

/**
 * The apps' JavaScript errors in Sentry (NativeJsErrorController, docs/features/mobile-apps/native-chrome.md "JS error
 * beacon"):
 *
 * - **Grouping:** the log handler sets no fingerprint, so the controller's `fingerprint` (message + file without the
 *   build's hash, NativeJsError::fingerprint()) becomes the event's - one bug is one issue across deploys and lines.
 * - **The beacon's body is withheld:** the SDK attaches the request body to every event (`send_default_pii`) - the
 *   page's raw report (its path, the message before cleaning) must not travel with it. What Sentry gets is the
 *   cleaned log context. The same for the navigation timing beacon (NativeNavTimingController): its body holds the
 *   pages' paths, and an exception while it answers (the profile lookup) would carry them along.
 *
 * Runs in `before_send` (SentryBeforeSend).
 */
final readonly class NativeJsErrorSentryGrouping
{
    public const string LOGGER = 'monolog.native_app';

    public const string BEACON_PATH = '/native/js-error';

    /** Beacons whose raw body never goes to Sentry */
    public const array WITHHELD_BODY_PATHS = [self::BEACON_PATH, '/native/nav-timing'];

    public function apply(Event $event): Event
    {
        $request = $event->getRequest();
        $url = $request['url'] ?? null;

        if (is_string($url) && in_array(parse_url($url, PHP_URL_PATH), self::WITHHELD_BODY_PATHS, true) && array_key_exists('data', $request)) {
            $request['data'] = OwnFieldsSentryScrubber::WITHHELD;
            $event->setRequest($request);
        }

        if ($event->getLogger() !== self::LOGGER) {
            return $event;
        }

        $context = $event->getExtra()['monolog.context'] ?? null;
        $fingerprint = is_array($context) ? ($context['fingerprint'] ?? null) : null;

        if (is_array($fingerprint) && $fingerprint !== [] && array_filter($fingerprint, 'is_string') === $fingerprint) {
            $event->setFingerprint(array_values($fingerprint));
        }

        return $event;
    }
}
