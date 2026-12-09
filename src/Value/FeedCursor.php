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
 */
readonly final class FeedCursor
{
    public function __construct(
        public DateTimeImmutable $occurredAt,
        public string $id,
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

        if (count($parts) !== 2 || Uuid::isValid($parts[1]) === false) {
            return null;
        }

        $occurredAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $parts[0], new DateTimeZone('UTC'));

        if ($occurredAt === false) {
            return null;
        }

        return new self($occurredAt, strtolower($parts[1]));
    }

    public function toString(): string
    {
        return rtrim(strtr(base64_encode($this->occurredAt->format('Y-m-d H:i:s.u') . '|' . $this->id), '+/', '-_'), '=');
    }

    public function sqlTimestamp(): string
    {
        return $this->occurredAt->format('Y-m-d H:i:s.u');
    }
}
