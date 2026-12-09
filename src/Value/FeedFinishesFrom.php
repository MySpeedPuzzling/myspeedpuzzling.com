<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Finishes from" in Customize feed: whose finishes fill the feed (Jan 2026-12-08: Everyone by default)
 */
enum FeedFinishesFrom: string
{
    case Everyone = 'everyone';
    case MyCountry = 'country';
    case Following = 'following';

    /**
     * "Show fewer like this" on somebody's finish: one step narrower, straight to Following without a country
     */
    public function stepDown(bool $hasCountry): self
    {
        return match ($this) {
            self::Everyone => $hasCountry ? self::MyCountry : self::Following,
            self::MyCountry, self::Following => self::Following,
        };
    }
}
