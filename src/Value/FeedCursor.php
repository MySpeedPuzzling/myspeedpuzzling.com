<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use Ramsey\Uuid\Uuid;

/**
 * Where the next page of Home's feed starts: the last row of the page before, newest first (keyset on
 * `feed_event (occurred_at, id)`). base64url of "Y-m-d H:i:s.u|id". A cursor that does not decode gives the first page,
 * never an error.
 *
 * The All chip's planned 24 hours (docs/features/home-feed/ranking.md) add the page mark: "Y-m-d H:i:s.u|id|mark" - the
 * moment is the 2-hour block edge where the page ended (a time, never a page number), the mark the uuid7 the first page
 * read up to. Every next page plans the same rows (`fe.id <= mark`, the window anchored at the mark's moment).
 */
readonly final class FeedCursor
{
    public function __construct(
        public DateTimeImmutable $occurredAt,
        public string $id,
        public null|string $pageMark = null,
    ) {
    }

    public static function tryFromString(mixed $value): null|self
    {
        if (!is_string($value) || $value === '' || strlen($value) > 200) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        if ($decoded === false) {
            return null;
        }

        $parts = explode('|', $decoded);

        if (count($parts) < 2 || count($parts) > 3 || Uuid::isValid($parts[1]) === false) {
            return null;
        }

        $pageMark = $parts[2] ?? null;

        if ($pageMark !== null && Uuid::isValid($pageMark) === false) {
            return null;
        }

        $occurredAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $parts[0], new DateTimeZone('UTC'));

        if ($occurredAt === false) {
            return null;
        }

        return new self($occurredAt, strtolower($parts[1]), $pageMark !== null ? strtolower($pageMark) : null);
    }

    public function toString(): string
    {
        $value = $this->occurredAt->format('Y-m-d H:i:s.u') . '|' . $this->id . ($this->pageMark !== null ? '|' . $this->pageMark : '');

        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public function sqlTimestamp(): string
    {
        return $this->occurredAt->format('Y-m-d H:i:s.u');
    }
}
