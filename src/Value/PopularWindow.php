<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The windows of the puzzle database's "popular now" view (docs/features/puzzle-overview/popular-puzzles.md): the
 * switch This week | This month | All time. Week and month are rolling and ranked by PopularPuzzles; All time is the
 * most-solved list - on the starting view under the popular view's hard rule (`initial_puzzles_v7`, PopularPuzzles).
 */
enum PopularWindow: string
{
    case Week = 'week';
    case Month = 'month';
    case AllTime = 'all-time';

    /**
     * The default view falls back to the next window while the shown one ranks fewer puzzles than this
     */
    public const int THIN_BELOW = 10;

    public function isRanked(): bool
    {
        return $this !== self::AllTime;
    }

    public function days(): int
    {
        return match ($this) {
            self::Week => 7,
            self::Month => 30,
            self::AllTime => throw new \LogicException('All time is the most-solved list, it has no rolling window.'),
        };
    }

    /**
     * The window's first moment: results entered since then count (and solved since that day)
     */
    public function since(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', $this->days()));
    }

    /**
     * The next window of the thin-window fallback (week -> month -> all time)
     */
    public function wider(): null|self
    {
        return match ($this) {
            self::Week => self::Month,
            self::Month => self::AllTime,
            self::AllTime => null,
        };
    }
}
