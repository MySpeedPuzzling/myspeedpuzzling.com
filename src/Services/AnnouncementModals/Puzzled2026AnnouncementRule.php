<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AnnouncementModals;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Value\AnnouncementModal;

/**
 * "Your Puzzled 2026 is ready" - the year-in-review story announced once (web only, like every announcement modal).
 * Both needed: the viewer has a story (PuzzledFeature, the single decision point - every signed-in player since
 * 2026-12-11) AND the announcement is on (PUZZLED_2026_ANNOUNCEMENT, off by default and on nowhere but in a test until
 * Jan switches it; docs/features/feature_flags.md). While it is off nothing is
 * claimed - the modal simply comes later, or never. A player without a solve of the year has no story, so no modal
 * either (PuzzledStoryAvailability - one EXISTS, asked only when the switch is on and the gate lets the viewer in).
 */
readonly final class Puzzled2026AnnouncementRule implements AnnouncementModalRule
{
    public function __construct(
        private PuzzledStoryAvailability $puzzledStoryAvailability,
        private bool $puzzled2026Announcement,
    ) {
    }

    public function modal(): AnnouncementModal
    {
        return AnnouncementModal::Puzzled2026;
    }

    public function isEligible(PlayerProfile $viewer, DateTimeImmutable $now): bool
    {
        return $this->puzzled2026Announcement && $this->puzzledStoryAvailability->isStoryFor($viewer);
    }
}
