<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayerRatingRanking;
use SpeedPuzzling\Web\Query\GetSkillTierProgress;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerSkillCalculator;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\MspRatingTimeline;
use SpeedPuzzling\Web\Value\SkillTierStanding;
use SpeedPuzzling\Web\Value\SkillTierState;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * Where a player stands, the first line of their profile under the tabs (docs/features/player-header.md "The line under the
 * tabs"): skill tier, place on the MSP Rating ladder, karma, and under it the few signs hardly anybody has (the team, a
 * moderator, an artist). Everything rides on the player's profile row; one small statement only on one's own profile without
 * a tier yet. What a tap on the tier or the place shows is read when its card opens. Nothing of a private profile hidden
 * from this viewer.
 */
#[AsTwigComponent]
final class PlayerStanding
{
    public null|PlayerProfile $player = null;

    public bool $isOwnProfile = false;

    /** What the tier's part says, null = none (SkillTierStanding, the decision of the card behind it as well) */
    public null|SkillTierStanding $tier = null;

    /** Their own profile without a tier yet: how many puzzles count so far ("6 of 10 puzzles"), else null */
    public null|int $countingPuzzles = null;

    public int $neededPuzzles = PlayerSkillCalculator::MINIMUM_QUALIFYING_PUZZLES;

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
        readonly private GetSkillTierProgress $getSkillTierProgress,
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

        $this->tier = SkillTierStanding::of($player, $viewer, besideSomething: $this->mspRatingRank !== null || $this->hasKarma);

        if ($this->tier?->state === SkillTierState::NotYet && $this->isOwnProfile && $this->hasResults) {
            $this->countingPuzzles = $this->getSkillTierProgress->countingPuzzles($player->playerId);
        }
    }
}
