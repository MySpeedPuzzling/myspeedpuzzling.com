<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use Sentry\Stacktrace;

/**
 * Nothing typed into the online venue's forms goes to Sentry (docs/features/online-competitions/venue.md §3): the
 * passcode (a guest's and the one an organiser saves), a guest's name and the name of the person they play for. With
 * `send_default_pii` the SDK attaches the request's body to every event, so any error or warning of these pages would
 * send them. On every `online_venue*` address the whole body is withheld - nothing in it explains a failure - and so are
 * the arguments of every stack frame, which pass the same values on. OnlineVenueSentryScrubberTest generates each of the
 * routes in each language, so a new one that this pattern misses fails there. The messages and entities that carry the
 * values are kept out by GenericObjectSerializer, the cookies' secrets by OnlineTokenSentryScrubber.
 */
final readonly class OnlineVenueSentryScrubber
{
    public const string WITHHELD = '[withheld]';

    private const string VENUE_PATH = '~^/(?:[a-z]{2}/)?(?:'
        . '(?:play|hrat)/'
        . '|(?:organization-online-venue|online-misto-organizace)/'
        . '|(?:online-competitions|online-souteze)/[^/]+/(?:attendance|prichody|waiting-at-check-in|cekaji-u-prichodu)(?:/|$)'
        . ')~i';

    public function scrub(Event $event): Event
    {
        $request = $event->getRequest();
        $url = $request['url'] ?? null;

        if (!is_string($url) || self::isVenueUrl($url) === false) {
            return $event;
        }

        if (($request['data'] ?? null) !== null) {
            $request['data'] = self::WITHHELD;
            $event->setRequest($request);
        }

        foreach ($event->getExceptions() as $exception) {
            self::withholdArguments($exception->getStacktrace());
        }

        self::withholdArguments($event->getStacktrace());

        return $event;
    }

    public static function isVenueUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && preg_match(self::VENUE_PATH, rawurldecode($path)) === 1;
    }

    private static function withholdArguments(null|Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            if ($frame->getVars() !== []) {
                $frame->setVars(array_fill_keys(array_keys($frame->getVars()), self::WITHHELD));
            }
        }
    }
}
