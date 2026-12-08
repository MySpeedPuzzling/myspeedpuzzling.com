<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AnnouncementModals;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Value\AnnouncementModal;

/**
 * "Your Puzzled 2026 is ready" - the year-in-review story announced once (web only, like every announcement modal).
 * Two switches, both needed: the story is visible to the viewer (PuzzledFeature, the single decision point - flag
 * PUZZLED_2026, admins always) AND the announcement is on (PUZZLED_2026_ANNOUNCEMENT, off by default and on nowhere
 * but in a test until Jan switches it at the launch; docs/features/feature_flags.md). While it is off nothing is
 * claimed - the modal simply comes later, or never.
 *
 * No query: the flag and the switch are parameters, the admin check is the session's.
 */
readonly final class Puzzled2026AnnouncementRule implements AnnouncementModalRule
{
    public function __construct(
        private PuzzledFeature $puzzledFeature,
        private bool $puzzled2026Announcement,
    ) {
    }

    public function modal(): AnnouncementModal
    {
        return AnnouncementModal::Puzzled2026;
    }

    public function isEligible(PlayerProfile $viewer, DateTimeImmutable $now): bool
    {
        return $this->puzzled2026Announcement && $this->puzzledFeature->isVisibleTo($viewer);
    }
}
