<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\SideMenuAudience;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Whether the result form asks "What did you solve?" on a puzzle that comes in bags (BAG_QUESTION,
 * docs/features/feature_flags.md)
 */
final readonly class BagQuestionFeature
{
    public function __construct(
        private Security $security,
        private string $bagQuestionAudience,
    ) {
    }

    public function isOn(): bool
    {
        return match (SideMenuAudience::fromSetting($this->bagQuestionAudience)) {
            SideMenuAudience::Nobody => false,
            SideMenuAudience::Admins => $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            SideMenuAudience::Everybody => true,
        };
    }
}
