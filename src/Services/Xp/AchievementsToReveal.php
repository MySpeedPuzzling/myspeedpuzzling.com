<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Xp;

use SpeedPuzzling\Web\Query\GetBadges;
use SpeedPuzzling\Web\Results\BadgeResult;
use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * How many achievements of the viewer wait for their reveal moment (badge_reveals). The player's achievements are kept
 * per request (FrankenPHP worker: reset between requests): Home asks whether to show the invite, the invite how many,
 * the profile's showcase shows the achievements themselves.
 */
final class AchievementsToReveal implements ResetInterface
{
    /** @var array<string, list<BadgeResult>> */
    private array $achievements = [];

    public function __construct(
        readonly private GetBadges $getBadges,
        readonly private XpFeatureGate $xpFeatureGate,
    ) {
    }

    public function countFor(PlayerProfile $viewer): int
    {
        if ($this->xpFeatureGate->isVisibleFor($viewer) === false || $viewer->achievementsOptedOut) {
            return 0;
        }

        return count(array_filter(
            $this->achievementsOf($viewer->playerId),
            static fn (BadgeResult $badge): bool => $badge->isRevealed() === false,
        ));
    }

    /**
     * The highest earned tier of every type (GetBadges::forPlayer()), whoever asks: the caller decides who may see them
     *
     * @return list<BadgeResult>
     */
    public function achievementsOf(string $playerId): array
    {
        return $this->achievements[$playerId] ??= $this->getBadges->forPlayer($playerId);
    }

    public function reset(): void
    {
        $this->achievements = [];
    }
}
