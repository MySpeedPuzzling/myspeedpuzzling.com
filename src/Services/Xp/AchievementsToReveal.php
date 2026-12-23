<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Xp;

use SpeedPuzzling\Web\Query\GetBadges;
use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * How many achievements of the viewer wait for their reveal moment (badge_reveals). Kept per request and player
 * (FrankenPHP worker: reset between requests): Home asks whether to show the invite, the invite how many.
 */
final class AchievementsToReveal implements ResetInterface
{
    /** @var array<string, int> */
    private array $counts = [];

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

        return $this->counts[$viewer->playerId] ??= count($this->getBadges->unrevealedForPlayer($viewer->playerId));
    }

    public function reset(): void
    {
        $this->counts = [];
    }
}
