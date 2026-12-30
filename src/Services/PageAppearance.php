<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\AppearanceCookie;
use SpeedPuzzling\Web\Value\AppearanceSetting;
use SpeedPuzzling\Web\Value\DarkModeAudience;
use SpeedPuzzling\Web\Value\DarkSheet;
use SpeedPuzzling\Web\Value\PageLook;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookup;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookupInterface;

/**
 * The one place that answers whether a page is drawn light, dark or as the device (docs/features/dark-mode.md). The
 * dark sheet's link, `color-scheme`, `theme-color`, the first-paint colours and what the apps' shell is told all come
 * from here, so they can never disagree. Nothing is kept between requests.
 */
final readonly class PageAppearance
{
    public function __construct(
        private RequestStack $requestStack,
        private OnlineEventPages $onlineEventPages,
        private PlatformDetector $platformDetector,
        private Security $security,
        private EntrypointLookupInterface $entrypointLookup,
        private string $darkMode,
    ) {
    }

    public function look(): PageLook
    {
        if ($this->neverTurns() || !$this->isOffered()) {
            return PageLook::Light;
        }

        // The shell gives its web view the chosen look and the page follows it, without a new load
        if (!$this->platformDetector->isWeb()) {
            return PageLook::Automatic;
        }

        return match ($this->setting()) {
            AppearanceSetting::Auto => PageLook::Automatic,
            AppearanceSetting::Light => PageLook::Light,
            AppearanceSetting::Dark => PageLook::Dark,
        };
    }

    /**
     * The sheet that makes this page dark, null on a page that stays light. Its link and the first-paint colours both ask here
     */
    public function darkSheet(): null|DarkSheet
    {
        return $this->look() === PageLook::Light ? null : $this->sheetOfThisDevice();
    }

    /**
     * Whether this person can have the dark look on this device at all. The cheap questions first: closed asks nothing
     * else, and only `admins` looks at who is signed in.
     */
    public function isOffered(): bool
    {
        $audience = DarkModeAudience::fromSetting($this->darkMode);

        if ($audience === DarkModeAudience::Nobody) {
            return false;
        }

        // An app that is out already cannot paint its bars dark: it stays light, with no choice
        if (!$this->platformDetector->isWeb() && !$this->platformDetector->hasBridgeComponent(PlatformDetector::APPEARANCE_COMPONENT)) {
            return false;
        }

        // Until a build has the sheet nothing turns dark. The interface does not know the question (Encore's own Twig function
        // asks the same way)
        if (!$this->entrypointLookup instanceof EntrypointLookup || !$this->entrypointLookup->entryExists($this->sheetOfThisDevice()->value)) {
            return false;
        }

        return $audience === DarkModeAudience::Everybody || $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    /**
     * Whether the page tells the shell the setting: every page while the look is offered, one that never turns too
     */
    public function isToldToShell(): bool
    {
        return !$this->platformDetector->isWeb() && $this->isOffered();
    }

    /**
     * The link at the foot of the website's pages. Not on a page that never turns: there it would seem to do nothing
     */
    public function isLinkedAtFoot(): bool
    {
        return $this->isOffered() && !$this->neverTurns();
    }

    /**
     * "Dark now follows your phone.": the page can turn by itself and nobody has chosen here yet. Whether it really is dark
     * only the browser knows (dark_notice_controller.js)
     */
    public function mayTellThatItFollows(): bool
    {
        $request = $this->requestStack->getMainRequest();

        return $request !== null
            && !AppearanceCookie::isSentWith($request)
            && $this->look() === PageLook::Automatic
            && $request->attributes->get('_route') !== 'settings_appearance';
    }

    /**
     * A page that stays light whatever was chosen. Displays, prints, the story and the studio have layouts of their own,
     * which know nothing of the dark sheet.
     */
    public function neverTurns(): bool
    {
        // The main request: an error page is drawn for a request of its own, which has lost the route
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        return is_string($route) && ($this->onlineEventPages->staysLight($route) || str_starts_with($route, 'admin'));
    }

    public function setting(): AppearanceSetting
    {
        $request = $this->requestStack->getMainRequest();

        return $request === null ? AppearanceSetting::Auto : AppearanceCookie::settingOf($request);
    }

    /**
     * Purple, but not under coral bars: an app paints those itself, and only one that says so has them in purple
     */
    private function sheetOfThisDevice(): DarkSheet
    {
        return $this->platformDetector->isWeb() || $this->platformDetector->hasBridgeComponent(PlatformDetector::PURPLE_APPEARANCE_COMPONENT)
            ? DarkSheet::Purple
            : DarkSheet::Coral;
    }
}
