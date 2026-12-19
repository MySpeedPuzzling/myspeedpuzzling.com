<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use Sentry\EventType;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The error code on the error page: the id of the Sentry event the failed request sent, so a player who writes to us
 * points at the exact issue (docs/features/sentry-error-code.md).
 *
 * Kept on the request's own attributes, never in this service or the SDK's runtime context: a FrankenPHP worker
 * serves many requests, and a Request object ends with its request, so no player can ever see another one's code.
 * The main request, because the error page renders in a sub-request of it. Only error events (an exception or a
 * warning log) - never a transaction; the latest one wins (the exception that broke the page is logged last, by
 * ErrorListener, just before it renders). An event Sentry drops before `before_send` (sampling, `ignore_exceptions`)
 * or a disabled Sentry (no DSN) leaves no code - the page shows none rather than one nobody can find.
 * Known gap: an event the transport drops after `before_send` (Sentry's rate limit during an error storm, a failed
 * send) still leaves its code - Sentry search then finds nothing; the generic error page shows a code for 5xx only.
 */
final readonly class SentryErrorCode
{
    public const string REQUEST_ATTRIBUTE = '_sentry_error_code';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function remember(Event $event): Event
    {
        if ($event->getType() === EventType::event()) {
            $this->requestStack->getMainRequest()?->attributes->set(self::REQUEST_ATTRIBUTE, (string) $event->getId());
        }

        return $event;
    }

    public function ofThisRequest(): null|string
    {
        $code = $this->requestStack->getMainRequest()?->attributes->get(self::REQUEST_ATTRIBUTE);

        return is_string($code) && $code !== '' ? $code : null;
    }
}
