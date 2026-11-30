<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\ModerationEscalationOverview;

/**
 * A page of a review queue with the items passed to the team ("Not sure", docs/features/moderation-escalation.md) at its
 * end - still listed (the queue's count stays what the page shows), but out of the way of what a moderator can decide.
 * Stable: the queue's own order is kept within both parts.
 */
final class WithTheTeamLast
{
    /**
     * @template T
     * @param list<T> $items
     * @param array<string, ModerationEscalationOverview> $escalations by item id
     * @param callable(T): string $idOf
     * @return list<T>
     */
    public static function sort(array $items, array $escalations, callable $idOf): array
    {
        $first = [];
        $last = [];

        foreach ($items as $item) {
            if (($escalations[strtolower($idOf($item))] ?? null)?->isOpen() === true) {
                $last[] = $item;
            } else {
                $first[] = $item;
            }
        }

        return [...$first, ...$last];
    }
}
