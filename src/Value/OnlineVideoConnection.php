<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A page's own connection to the day's video hall, as its heartbeat reports it (`connection: {id, joinedAtMs}`, RealtimeKit
 * only): the id every other page sees it under - another one after each reconnect (venue.md §2.1, measured) - and when the
 * page joined with it, by its device's clock: what tells the newer of two reports of one device apart.
 */
final readonly class OnlineVideoConnection
{
    private function __construct(
        public string $id,
        public int $joinedAtMs,
    ) {
    }

    /**
     * Null: not in the hall now, a page that does not say so, or nothing RealtimeKit would give out
     */
    public static function read(mixed $value): null|self
    {
        if (!is_array($value)) {
            return null;
        }

        $id = $value['id'] ?? null;
        $joinedAtMs = $value['joinedAtMs'] ?? null;

        if (!is_string($id) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) !== 1 || !is_int($joinedAtMs) || $joinedAtMs <= 0) {
            return null;
        }

        return new self($id, $joinedAtMs);
    }
}
