<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\SideMenuAudience;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether the list under a field goes down to the keyboard of a phone on this page, on the website and in the apps
 * (assets/list_end.js, docs/design-system/forms.md "The list under a field"). Never on the pages of online events, which stay
 * as they are until the events of February 2027 are over.
 */
final readonly class ListsToKeyboard
{
    public function __construct(
        private OnlineEventPages $onlineEventPages,
        private RequestStack $requestStack,
        private Security $security,
        private string $listsToKeyboardAudience,
    ) {
    }

    /**
     * The cheap questions first: only `admins` looks at who is signed in
     */
    public function isOn(): bool
    {
        $audience = SideMenuAudience::fromSetting($this->listsToKeyboardAudience);

        if ($audience === SideMenuAudience::Nobody || $this->staysAsItIs()) {
            return false;
        }

        return $audience === SideMenuAudience::Everybody || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    private function staysAsItIs(): bool
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        return is_string($route) && $this->onlineEventPages->includes($route);
    }
}
