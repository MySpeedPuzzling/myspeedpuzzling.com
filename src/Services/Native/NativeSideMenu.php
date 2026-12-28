<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\SideMenuAudience;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Whether this app gets the menu that lies under the page (docs/features/mobile-apps/side-menu.md): its ☰ on the left of a
 * tab's first page. Every other app, and this one while the switch of its phone is off, keeps today's ☰ and menu. Each
 * page says it anew, so the switch works without a new version of the app.
 */
final readonly class NativeSideMenu
{
    /** The name in the user agent of an app that can show it */
    public const string COMPONENT = 'side-menu';

    /**
     * From this version on the app dims the page beside the menu more and paints a lighter ground behind the clock in the dark
     * (side-menu.md "In the dark"). An older one keeps the darker ground: any other would leave a seam there.
     */
    public const string LIFTED_FROM_APP_VERSION = '1.4.1';

    public function __construct(
        private PlatformDetector $platformDetector,
        private Security $security,
        private string $sideMenuIos,
        private string $sideMenuAndroid,
    ) {
    }

    public static function isLiftedIn(string $userAgent): bool
    {
        $version = PlatformDetector::appVersion($userAgent);

        return $version !== null && version_compare($version, self::LIFTED_FROM_APP_VERSION, '>=');
    }

    /**
     * The cheap questions first: only `admins` looks at who is signed in
     */
    public function isOffered(): bool
    {
        if (!$this->platformDetector->hasBridgeComponent(self::COMPONENT)) {
            return false;
        }

        $audience = SideMenuAudience::fromSetting(match ($this->platformDetector->detect()) {
            Platform::Ios => $this->sideMenuIos,
            Platform::Android => $this->sideMenuAndroid,
            Platform::Web => '',
        });

        return match ($audience) {
            SideMenuAudience::Nobody => false,
            SideMenuAudience::Admins => $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            SideMenuAudience::Everybody => true,
        };
    }
}
