<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who gets Home's feed (flag HOME_FEED, docs/features/feature_flags.md): admins always (not moderators, D16), everybody
 * - guests included - while the flag is on. The single decision point: HubController, every `hub_feed_*` route (404
 * otherwise) and the Twig function `home_feed_visible()` ask here. The writers, the backfill and the prune run whatever
 * the flag says, so the log is full the day it goes on.
 */
readonly final class HomeFeedFeature
{
    public function __construct(
        private Security $security,
        private bool $homeFeed,
    ) {
    }

    public function isVisible(): bool
    {
        return $this->homeFeed || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }
}
