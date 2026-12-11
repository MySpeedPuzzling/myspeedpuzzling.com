<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who gets puzzle Q&A (flag FEED_QA, docs/features/feature_flags.md, docs/features/home-feed/phase-5-puzzle-qa.md "The
 * decision points") - the CommentsFeature shape, a switch of its own. While dark only admins see it AND only admins are
 * routed to (isOnFor() in the routing statement and the bell rows). Holds no state (worker mode safe).
 */
readonly final class PuzzleQaFeature
{
    public function __construct(
        private Security $security,
        private bool $feedQa,
    ) {
    }

    /**
     * The session: the flag on (guests included), or an admin
     */
    public function isVisible(): bool
    {
        return $this->feedQa || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    /**
     * A given player without a session (a routed receiver, a notification's receiver): the flag on, or that player is
     * an admin
     */
    public function isOnFor(bool $playerIsAdmin): bool
    {
        return $this->feedQa || $playerIsAdmin;
    }

    /**
     * For SQL: the flag alone (a statement adds "OR player.is_admin" itself)
     */
    public function isOn(): bool
    {
        return $this->feedQa;
    }
}
