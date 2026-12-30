<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * Several looks at the notifications page close together are one sitting (docs/features/notifications.md "New and seen"):
 * somebody opens a line, comes Back for the next one, or opens the bell on another tab of the app. What was new at the first
 * look stays new, what came in meanwhile is new as well, and the list is as long as it was opened.
 */
final readonly class NotificationsSitting
{
    /** Nobody looked for so long: the next look begins anew */
    private const int PAUSE_SECONDS = 1800;

    /** ... and so does one long after the first look */
    private const int LONGEST_SECONDS = 7200;

    /** The last look is written down again only when it is older, or every opening would write the session */
    private const int WRITE_SECONDS = 300;

    /**
     * @param array<string, int> $rows how many notifications each list of the page ("you", "times") was opened to
     */
    private function __construct(
        private string $playerId,
        public int $since,
        private int $lookedAt,
        private array $rows,
    ) {
    }

    public static function begin(string $playerId, DateTimeImmutable $since, DateTimeImmutable $now): self
    {
        return new self($playerId, $since->getTimestamp(), $now->getTimestamp(), []);
    }

    /**
     * @param mixed $stored toArray() of an earlier look
     * @return null|self null when it is over, or somebody else's (signed in over them without a sign-out)
     */
    public static function goingOn(mixed $stored, string $playerId, DateTimeImmutable $now): null|self
    {
        if (
            !is_array($stored)
            || ($stored['player'] ?? null) !== $playerId
            || !is_int($stored['since'] ?? null)
            || !is_int($stored['looked_at'] ?? null)
            || !is_array($stored['rows'] ?? null)
            || $now->getTimestamp() - $stored['looked_at'] > self::PAUSE_SECONDS
            || $now->getTimestamp() - $stored['since'] > self::LONGEST_SECONDS
        ) {
            return null;
        }

        return new self($playerId, $stored['since'], $stored['looked_at'], array_filter($stored['rows'], static fn (mixed $rows, mixed $list): bool => is_string($list) && is_int($rows), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * How many notifications the list begins with: as many as were shown, and what came in on top of them
     */
    public function rowsOf(string $list, int $arrived, int $atLeast): int
    {
        return isset($this->rows[$list]) ? min(KeptRows::UP_TO, max($atLeast, $this->rows[$list]) + $arrived) : $atLeast;
    }

    public function hasOpened(NotificationList $list): bool
    {
        return isset($this->rows[$list->value]);
    }

    /**
     * @param DateTimeImmutable $since when this look began: "Show all" of the dropdown may bring an earlier one
     */
    public function looked(DateTimeImmutable $since, DateTimeImmutable $now, string $list, int $rows): self
    {
        $at = $now->getTimestamp();

        return new self(
            $this->playerId,
            min($this->since, $since->getTimestamp()),
            $at - $this->lookedAt >= self::WRITE_SECONDS ? $at : $this->lookedAt,
            [$list => min(KeptRows::UP_TO, $rows)] + $this->rows,
        );
    }

    /**
     * @return array{player: string, since: int, looked_at: int, rows: array<string, int>}
     */
    public function toArray(): array
    {
        $rows = $this->rows;
        ksort($rows);

        return ['player' => $this->playerId, 'since' => $this->since, 'looked_at' => $this->lookedAt, 'rows' => $rows];
    }
}
