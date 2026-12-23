<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\AchievementsToReveal;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * Invite to the achievement reveal moment (badge_reveals) — on the membership page (where Stripe checkout lands),
 * the free trial's welcome page and Home, for members who still have unrevealed achievements waiting.
 */
#[AsTwigComponent]
final class XpRevealInvite
{
    public null|string $playerId = null;

    public int $unrevealedCount = 0;

    public function __construct(
        readonly private AchievementsToReveal $achievementsToReveal,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[PostMount]
    public function load(): void
    {
        if ($this->playerId === null) {
            return;
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $viewer->playerId !== $this->playerId) {
            return;
        }

        $this->unrevealedCount = $this->achievementsToReveal->countFor($viewer);
    }
}
