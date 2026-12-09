<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who gets reactions on results (👏, ♡ Want it), the story share card and the two notifications they bring (flag
 * FEED_REACTIONS, docs/features/feature_flags.md, docs/features/home-feed/phase-3-reactions-share.md "The two switches") -
 * a switch of its own, independent of the feed's HOME_FEED (Jan 2026-12-09). The single decision point: every
 * `result_social_*` route (404 otherwise), the Twig function `reactions_visible()`, the notification writers and the
 * story card image ask here. Holds no state (worker mode safe).
 */
readonly final class ReactionsFeature
{
    public function __construct(
        private Security $security,
        private bool $feedReactions,
    ) {
    }

    /**
     * The session: the flag on (guests included), or an admin
     */
    public function isVisible(): bool
    {
        return $this->feedReactions || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    /**
     * A given player, without a session: a notification's receiver, a story card's owner (the apps download the card
     * without cookies - the PuzzledFeature::isOwnCardServed() precedent), the settings forms. The flag on, or that
     * player is an admin.
     */
    public function isOnFor(bool $playerIsAdmin): bool
    {
        return $this->feedReactions || $playerIsAdmin;
    }

    public function isOn(): bool
    {
        return $this->feedReactions;
    }
}
