<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\SideMenuAudience;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Whether puzzle chess is there for who is looking (PUZZLE_CHESS, docs/features/feature_flags.md)
 */
final readonly class PuzzleChessFeature
{
    public function __construct(
        private Security $security,
        private string $puzzleChessAudience,
    ) {
    }

    public function isOn(): bool
    {
        return match (SideMenuAudience::fromSetting($this->puzzleChessAudience)) {
            SideMenuAudience::Nobody => false,
            SideMenuAudience::Admins => $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            SideMenuAudience::Everybody => true,
        };
    }

    /**
     * For a page that does not ask who is looking (PuzzleChessCopyController)
     */
    public function isOnForEverybody(): bool
    {
        return SideMenuAudience::fromSetting($this->puzzleChessAudience) === SideMenuAudience::Everybody;
    }
}
