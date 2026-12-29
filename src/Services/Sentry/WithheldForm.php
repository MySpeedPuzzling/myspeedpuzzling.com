<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use Sentry\Stacktrace;

/**
 * An event of a page whose form is personal goes to Sentry without what was typed: the whole body of the request is
 * withheld - nothing in it explains a failure - and so are the arguments of every stack frame, which pass it on.
 */
final readonly class WithheldForm
{
    public const string WITHHELD = '[withheld]';

    /** The path of the page the event comes from, decoded; null for an event of no page */
    public static function pathOf(Event $event): null|string
    {
        $url = $event->getRequest()['url'] ?? null;
        $path = is_string($url) ? parse_url($url, PHP_URL_PATH) : null;

        return is_string($path) ? rawurldecode($path) : null;
    }

    public static function withhold(Event $event): Event
    {
        $request = $event->getRequest();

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

    private static function withholdArguments(null|Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            if ($frame->getVars() !== []) {
                $frame->setVars(array_fill_keys(array_keys($frame->getVars()), self::WITHHELD));
            }
        }
    }
}
