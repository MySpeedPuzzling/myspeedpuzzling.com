<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the bell shows (docs/features/notifications.md "The bell's count"): the number counts only news about the
 * reader; new finishes of the puzzlers they follow - 98 % of all notifications - are a small dot without a number.
 */
final readonly class BellCount
{
    public function __construct(
        public int $aboutYou,
        public bool $finishes,
    ) {
    }

    public static function nothingNew(): self
    {
        return new self(0, false);
    }

    public function isLit(): bool
    {
        return $this->aboutYou > 0 || $this->finishes;
    }
}
