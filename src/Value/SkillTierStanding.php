<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * The skill tier of a player as one viewer may see it (docs/features/player-header.md "The line under the tabs"): the one
 * decision for the line on the profile and for the card a tap on it opens. Everything rides on the profile row.
 */
readonly final class SkillTierStanding
{
    /** The smallest step the page can write: nobody is "Top 0.0%" or has "0.0% to go" */
    private const float SMALLEST_SHARE = 0.1;

    /** The way to the next tier is never drawn empty or full: a tier just reached has begun, one not reached is not done */
    private const float WAY_FROM = 2.0;
    private const float WAY_TO = 98.0;

    private function __construct(
        public SkillTierState $state,
        public null|SkillTier $tier = null,
        /**
         * "Faster than 87.6% of players" - null when the number is nobody's business: a private profile keeps the tier's name
         * for those who may see the profile (the batch computes it for private players too), never the number
         */
        public null|float $percentile = null,
    ) {
    }

    /**
     * Out of the rankings = nothing at all; not ranked yet = a quiet "No tier yet" (members only, like the tier); private
     * profiles never get the "yet" or the lock. A guest gets no lock, and it never stands alone ($besideSomething: a place or
     * karma): a page never opens with nothing but what one cannot see.
     */
    public static function of(PlayerProfile $player, null|PlayerProfile $viewer, bool $besideSomething): null|self
    {
        $own = $viewer !== null && $viewer->playerId === $player->playerId;

        if ($viewer === null || $player->rankingOptedOut || ($player->isPrivate && $own === false)) {
            return null;
        }

        if ($viewer->activeMembership === false) {
            return $player->isPrivateProfile || $besideSomething === false ? null : new self(SkillTierState::Locked);
        }

        if ($player->skillTier !== null) {
            return new self(SkillTierState::Tier, $player->skillTier, $player->isPrivateProfile ? null : $player->skillPercentile);
        }

        return $player->isPrivateProfile ? null : new self(SkillTierState::NotYet);
    }

    /**
     * Whether a tap opens the card with the details: only where there is something to say that is not on the line
     */
    public function hasDetails(): bool
    {
        return $this->state === SkillTierState::NotYet || $this->percentile !== null;
    }

    /**
     * The share as it is written: 12.4 for "Top 12.4%"
     */
    public static function shareOf(float $percentile): float
    {
        return round(max(self::SMALLEST_SHARE, 100.0 - $percentile), 1);
    }

    public function nextTier(): null|SkillTier
    {
        return $this->tier?->nextTier();
    }

    /**
     * How much of the way from the start of this tier to the next one is behind the player, in percent
     */
    public function wayToNextTier(): null|float
    {
        $next = $this->nextTier();

        if ($this->tier === null || $next === null || $this->percentile === null) {
            return null;
        }

        $from = $this->tier->minimumPercentile();
        $way = ($this->percentile - $from) / ($next->minimumPercentile() - $from) * 100.0;

        return max(self::WAY_FROM, min(self::WAY_TO, $way));
    }

    /**
     * What is missing to the next tier, in the points of the share: 3.1 between "Top 4.1%" and "Top 1%"
     */
    public function gapToNextTier(): null|float
    {
        $next = $this->nextTier();

        if ($next === null || $this->percentile === null) {
            return null;
        }

        return max(self::SMALLEST_SHARE, round($next->minimumPercentile() - $this->percentile, 1));
    }
}
