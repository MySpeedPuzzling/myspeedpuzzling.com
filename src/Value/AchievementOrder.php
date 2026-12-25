<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The order of a player's achievements (?order=): no filter, so it stands apart from them (docs/design-system/filters.md).
 */
enum AchievementOrder: string
{
    /** Each filter's own: the best tiers first, the newest first, the closest first */
    case Usual = 'usual';
    case RarestFirst = 'rarest';

    public function translationKey(): string
    {
        return $this === self::RarestFirst ? 'badges.shelf.filter_rarest' : 'sorting.default_order';
    }
}
