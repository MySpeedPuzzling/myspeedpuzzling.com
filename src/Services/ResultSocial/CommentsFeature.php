<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who gets comments on results (flag FEED_COMMENTS, docs/features/feature_flags.md, docs/features/home-feed/
 * phase-4-comments.md "The decision points") - the ReactionsFeature shape, a switch of its own. The player's own opt-out
 * sits on top of it in CommentsVisibility - ask that one for anything a player sees or is told. Holds no state (worker
 * mode safe).
 */
readonly final class CommentsFeature
{
    public function __construct(
        private Security $security,
        private bool $feedComments,
    ) {
    }

    /**
     * The session: the flag on (guests included), or an admin
     */
    public function isVisible(): bool
    {
        return $this->feedComments || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    /**
     * A given player without a session (a notification's receiver): the flag on, or that player is an admin
     */
    public function isOnFor(bool $playerIsAdmin): bool
    {
        return $this->feedComments || $playerIsAdmin;
    }

    public function isOn(): bool
    {
        return $this->feedComments;
    }
}
