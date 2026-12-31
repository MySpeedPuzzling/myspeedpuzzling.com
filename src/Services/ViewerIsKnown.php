<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether the page can say if somebody is signed in. It cannot when the request was refused before its firewall had a turn - an
 * address no route knows, a wrong method - or when the address has no sign-in at all: everybody looks like a guest there. Such a
 * page has a plain "Me" in place of the face or "Sign in" and does not tell the apps that somebody signed out
 * (.claude/rules/frontend.md).
 */
readonly final class ViewerIsKnown
{
    /** Set by Symfony's FirewallMap when the firewall reads the request. ErrorPageViewerTest notices when it is called otherwise */
    private const string READ_BY_THE_FIREWALL = '_firewall_context';

    public function __construct(
        private RequestStack $requestStack,
        private Security $security,
    ) {
    }

    public function isKnown(): bool
    {
        $request = $this->requestStack->getMainRequest();

        // An error page is made in a request of its own inside the one that failed. Every other page was let through by the firewall
        if ($request === null || $request === $this->requestStack->getCurrentRequest()) {
            return true;
        }

        return $request->attributes->has(self::READ_BY_THE_FIREWALL)
            && $this->security->getFirewallConfig($request)?->isSecurityEnabled() === true;
    }
}
