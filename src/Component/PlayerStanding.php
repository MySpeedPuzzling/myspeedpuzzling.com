<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayerRatingRanking;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\MspRatingTimeline;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * Where a player stands, the first line of their profile under the tabs (docs/features/player-header.md "The line under the
 * tabs"): skill tier, place on the MSP Rating ladder, karma, and under it the few signs hardly anybody has (the team, a
 * moderator, an artist). Everything rides on the player's profile row - no query. Nothing of a private profile hidden from
 * this viewer.
 */
#[AsTwigComponent]
final class PlayerStanding
{
    public null|PlayerProfile $player = null;

    public bool $isOwnProfile = false;

    /** 'tier' | 'no_tier_yet' | 'locked' | null - see tier() */
    public null|string $tier = null;

    /**
     * The player's own share under the tier: "Top 12.4%" for 87.6, the same number and the same words as the card on Statistics
     * (macro `own_share`), in every tier
     */
    public null|float $skillPercentile = null;

    /** The statistics page has its part "How fast" only for a player with results: the tier leads there, else to what a tier is */
    public bool $hasResults = false;

    /** The player's place on the MSP Rating ladder (null = not on it) */
    public null|int $mspRatingRank = null;

    /**
     * Places gained (negative = lost) since the day the ladder's movement compares with, null when there is nothing to
     * compare (new on the ladder, no stored day) (docs/features/msp-rating-history.md)
     */
    public null|int $mspRatingPlacesGained = null;

    public null|DateTimeImmutable $mspRatingMoveSince = null;

    public bool $hasKarma = false;

    /** The badge of honour: 'team' (admins) | 'moderator' | null - one, the team first */
    public null|string $role = null;

    public bool $isHidden = false;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private ClockInterface $clock,
    ) {
    }

    #[PostMount]
    public function prepare(): void
    {
        $player = $this->player;
        assert($player !== null);

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $this->isOwnProfile = $viewer !== null && $viewer->playerId === $player->playerId;
        $this->isHidden = $player->isPrivate && $this->isOwnProfile === false;

        if ($this->isHidden) {
            return;
        }

        $this->role = $player->isAdmin ? 'team' : ($player->isModerator ? 'moderator' : null);
        // Karma launched with XP: the one launch switch (docs/features/karma.md)
        $this->hasKarma = $player->karma > 0 && $player->karmaOptedOut === false && $this->xpFeatureGate->isVisibleFor($viewer);
        $this->mspRatingRank = $player->rankingOptedOut ? null : $player->mspRatingRank;

        if ($this->mspRatingRank !== null && $player->mspRatingRankBefore !== null) {
            $this->mspRatingPlacesGained = $player->mspRatingRankBefore - $this->mspRatingRank;
            $this->mspRatingMoveSince = MspRatingTimeline::moveReferenceDay($this->clock->now(), GetPlayerRatingRanking::MOVE_DAYS);
        }

        $this->tier = $this->tier($viewer);

        if ($this->tier === 'tier' && $player->isPrivateProfile === false) {
            $this->skillPercentile = $player->skillPercentile;
        }
    }

    /**
     * Opted out of rankings = nothing at all; not ranked yet = a quiet "No tier yet" (members only, like the tier); private
     * profiles have no tiers, so they never get the "yet" or the lock either. A guest gets no lock, and it never stands alone:
     * a page never opens with nothing but what one cannot see.
     */
    private function tier(null|PlayerProfile $viewer): null|string
    {
        $player = $this->player;
        assert($player !== null);

        if ($player->rankingOptedOut || $viewer === null) {
            return null;
        }

        if ($viewer->activeMembership === false) {
            return $player->isPrivateProfile || ($this->mspRatingRank === null && $this->hasKarma === false) ? null : 'locked';
        }

        // The tier rides on the player's profile row (GetPlayerProfile::byId()) - no query of its own
        if ($player->skillTier !== null) {
            return 'tier';
        }

        return $player->isPrivateProfile ? null : 'no_tier_yet';
    }
}
