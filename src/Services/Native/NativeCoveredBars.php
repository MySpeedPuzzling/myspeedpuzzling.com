<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\SideMenuAudience;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Whether the bars of this app change with a window that is open over the page (docs/features/mobile-apps/native-chrome.md "The
 * bars and an open window"). Every other app, and this one while the switch of its phone is off, gets the page and hears the
 * messages it always did. Each page says it anew, so the switch works without a new version of the app.
 */
final readonly class NativeCoveredBars
{
    /** The name in the user agent of an app that can do it */
    public const string COMPONENT = 'bars';

    public function __construct(
        private PlatformDetector $platformDetector,
        private Security $security,
        private string $coveredBarsIos,
        private string $coveredBarsAndroid,
    ) {
    }

    /**
     * The cheap questions first: only `admins` looks at who is signed in
     */
    public function areOffered(): bool
    {
        if (!$this->platformDetector->hasBridgeComponent(self::COMPONENT)) {
            return false;
        }

        $audience = SideMenuAudience::fromSetting(match ($this->platformDetector->detect()) {
            Platform::Ios => $this->coveredBarsIos,
            Platform::Android => $this->coveredBarsAndroid,
            Platform::Web => '',
        });

        return match ($audience) {
            SideMenuAudience::Nobody => false,
            SideMenuAudience::Admins => $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            SideMenuAudience::Everybody => true,
        };
    }
}
