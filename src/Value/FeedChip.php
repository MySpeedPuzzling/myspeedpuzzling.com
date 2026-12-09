<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The chips above Home's feed. Every launch opens on All (D6): the chip is never stored.
 */
enum FeedChip: string
{
    case All = 'all';
    case Following = 'following';
    case Photos = 'photos';
    case Records = 'records';
    case Market = 'market';
    case Events = 'events';

    public static function fromQuery(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::All) : self::All;
    }

    /**
     * Chips that show every row they match one by one, never in group cards
     */
    public function groupsLeftovers(): bool
    {
        return $this === self::All;
    }
}
