<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\SideMenuAudience;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether this page of the website carries the bar with the five places at the bottom of a phone, and the header that goes
 * with it (docs/design-system/phone-bar.md). Never in the apps, they have their own; never on the pages of online events,
 * the displays, the Results desk and the participants sheet, which stay as they are until the events of February 2027 are over.
 */
final readonly class PhoneBar
{
    public function __construct(
        private PlatformDetector $platformDetector,
        private OnlineEventPages $onlineEventPages,
        private RequestStack $requestStack,
        private Security $security,
        private string $phoneBarWeb,
    ) {
    }

    /**
     * The cheap questions first: only `admins` looks at who is signed in
     */
    public function isOn(): bool
    {
        $audience = SideMenuAudience::fromSetting($this->phoneBarWeb);

        if ($audience === SideMenuAudience::Nobody || !$this->platformDetector->isWeb() || $this->staysAsItIs()) {
            return false;
        }

        return $audience === SideMenuAudience::Everybody || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    private function staysAsItIs(): bool
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        return is_string($route) && $this->onlineEventPages->staysLight($route);
    }
}
