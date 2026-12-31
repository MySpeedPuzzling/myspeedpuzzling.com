<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Applause, or "was faster than you", of one heading and month as one row (docs/features/notifications.md "Folding")
 */
final readonly class NotificationFold
{
    /**
     * @param string $key its name, the same at every look: an open fold is found again by it
     * @param int $size how many finishes, those that did not come with it too
     * @param list<string> $ids their notifications
     */
    public function __construct(
        public string $key,
        public int $size,
        public int $new,
        public array $ids,
    ) {
    }

    public function isApplause(): bool
    {
        return str_starts_with($this->key, 'applause-');
    }
}
