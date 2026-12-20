<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The connection a page's camera is in the day's video hall with, as its heartbeat reports it (`connection: {id, sinceMs}`,
 * RealtimeKit only; null while the page sends none): the id every other page sees it under - another one after each
 * reconnect (venue.md §2.1, measured) - and since when the camera goes out, by the server's clock as the page knows it:
 * what tells the newer of two reports of one device apart.
 */
final readonly class OnlineVideoConnection
{
    private function __construct(
        public string $id,
        public int $sinceMs,
    ) {
    }

    /**
     * Null: no camera in the hall now, a page that does not say so, or nothing RealtimeKit would give out.
     */
    public static function read(mixed $value): null|self
    {
        if (!is_array($value)) {
            return null;
        }

        $id = $value['id'] ?? null;
        $sinceMs = $value['sinceMs'] ?? null;

        if (!is_string($id) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) !== 1 || !is_int($sinceMs) || $sinceMs <= 0) {
            return null;
        }

        return new self($id, $sinceMs);
    }
}
