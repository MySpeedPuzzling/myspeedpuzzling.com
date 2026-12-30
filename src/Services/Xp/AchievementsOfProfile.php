<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Xp;

use SpeedPuzzling\Web\Results\AchievementsRow;
use SpeedPuzzling\Web\Results\BadgeResult;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\BadgeType;

/**
 * The row "Achievements" of a profile: three medals, how many of all, and the points on a computer (docs/features/player-profile.md) - null where the viewer
 * may not see them (XpFeatureGate) or the player hid them. A member's achievements were read for the page already.
 */
readonly final class AchievementsOfProfile
{
    private const int MEDALS = 3;

    public function __construct(
        private AchievementsToReveal $achievementsToReveal,
        private XpFeatureGate $xpFeatureGate,
    ) {
    }

    public function rowFor(PlayerProfile $player, null|PlayerProfile $viewer): null|AchievementsRow
    {
        if ($this->xpFeatureGate->showsAchievementsOf($player, $viewer) === false) {
            return null;
        }

        $own = $viewer?->playerId === $player->playerId;

        if ($player->activeMembership === false) {
            return new AchievementsRow(forMembers: $player->achievementPoints > 0);
        }

        $all = $this->achievementsToReveal->achievementsOf($player->playerId);
        // What the owner has not revealed yet is never shown before the reveal; everybody else sees every medal
        $shown = array_values(array_filter($all, static fn (BadgeResult $badge): bool => $own === false || $badge->isRevealed() || $badge->id === null));

        if ($own === false && $shown === []) {
            return null;
        }

        // The one-offs (Early Adopter, Santa Claus) first, then the highest tier, the newest first within a tier: the order of
        // the achievements page
        $rank = static fn (BadgeResult $badge): int => $badge->tier === null ? PHP_INT_MAX : $badge->tier->value;
        usort($shown, static fn (BadgeResult $a, BadgeResult $b): int => [$rank($b), $b->earnedAt] <=> [$rank($a), $a->earnedAt]);

        // A one-off is in its holders' numbers only, as on the achievements page: nobody is short of one they cannot earn
        $oneOffs = count(BadgeType::heldSingleTier($all));

        return new AchievementsRow(
            medals: array_slice($shown, 0, self::MEDALS),
            earned: count(array_filter($all, static fn (BadgeResult $badge): bool => $badge->type->isTiered())) + $oneOffs,
            total: count(array_filter(BadgeType::cases(), static fn (BadgeType $type): bool => $type->isTiered())) + $oneOffs,
            toReveal: count($all) - count($shown),
        );
    }
}
