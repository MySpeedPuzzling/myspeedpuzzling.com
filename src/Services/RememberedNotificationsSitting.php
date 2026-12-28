<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\NotificationsSitting;
use Symfony\Component\HttpFoundation\Request;

/**
 * The reader's sitting at the notifications page, in their session: the same on every tab of the app, another one on another
 * device and in a private window. A request without a session starts none, and nothing is written when nothing changed.
 */
final readonly class RememberedNotificationsSitting
{
    private const string KEY = 'notifications_sitting';

    public function of(Request $request, string $playerId, DateTimeImmutable $now): null|NotificationsSitting
    {
        return $this->hasSession($request) ? NotificationsSitting::goingOn($request->getSession()->get(self::KEY), $playerId, $now) : null;
    }

    public function keep(Request $request, NotificationsSitting $sitting): void
    {
        if ($this->hasSession($request) && $request->getSession()->get(self::KEY) !== $sitting->toArray()) {
            $request->getSession()->set(self::KEY, $sitting->toArray());
        }
    }

    /**
     * Its cookie came with the request, or signing in from the remember-me cookie has just started one
     */
    private function hasSession(Request $request): bool
    {
        return $request->hasPreviousSession() || ($request->hasSession() && $request->getSession()->isStarted());
    }
}
