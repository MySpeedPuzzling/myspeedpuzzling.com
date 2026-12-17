<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;

/**
 * Opening the notifications marks them all read at once, yet what was new must still look new while the reader looks at
 * it (docs/features/notifications.md "New and seen"): a row is new when it is unread or was read at this look - since
 * the moment the list was opened. The list carries that moment and every further load of the same look ("Show new",
 * "Show more") sends it back as `?since=` (unix seconds - `read_at` has no fraction either).
 */
final readonly class NotificationsSeen
{
    /** A look older than this is over: an old address opened again shows nothing as new */
    private const int LOOK_SECONDS = 3600;

    /**
     * @param bool $goesOn a further page of the list ("Show more"), however late: it is cut from the same order as the
     *     page before, or rows would be skipped and repeated
     */
    public static function since(Request $request, DateTimeImmutable $now, bool $goesOn = false): DateTimeImmutable
    {
        $since = $request->query->getInt('since');

        if ($since <= 0 || $since > $now->getTimestamp() || ($goesOn === false && $since < $now->getTimestamp() - self::LOOK_SECONDS)) {
            return $now->setTimestamp($now->getTimestamp());
        }

        return $now->setTimestamp($since);
    }
}
