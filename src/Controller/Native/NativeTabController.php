<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Native\NativeLanguage;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\AccountDeletedNoticeCookie;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The start URL of each native tab (docs/features/mobile-apps/README.md D4): locale-free, so the server picks the
 * language (the player's profile, else the WebView's Accept-Language, else English) and the destination - which can
 * change without a store release. Always a single redirect straight to the final page (Hotwire Native iOS 1.3.1 #274
 * reloads redirect chains). A guest's Add and Profile tabs start on a sign-in gate page (NativeSignInGateController),
 * never on the sign-in modal: a modal cannot be a tab's first screen. A signed-in player's Profile tab starts on the
 * "You" page in shells with the native top bar (`top-bar`, NativeYouController), on the own profile in older ones.
 *
 * `/native/signed-in` is the Profile tab's start under another name: where the e-mailed sign-in link lands in the
 * Android app (LoginLinkSuccessHandler). The Android path configuration gives it `replace_root`, so the link's page and
 * the guest gate under it go and the tab is left on its first screen, as after a sign-in in the sheet
 * (docs/features/mobile-apps/native-chrome.md "Sign-in link lands at the Me tab's root").
 */
final class NativeTabController extends AbstractController
{
    public const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    public const string SIGNED_IN = '/native/signed-in';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/native/tab/{tab}',
        name: 'native_tab',
        requirements: ['tab' => 'home|puzzles|add|community|profile'],
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    #[Route(
        path: self::SIGNED_IN,
        name: 'native_signed_in',
        defaults: ['tab' => 'profile', UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(string $tab, Request $request): RedirectResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $locale = self::localeFor($profile, $request);

        $url = match ($tab) {
            'home' => $profile !== null
                ? $this->generateUrl('hub', ['_locale' => $locale])
                : $this->generateUrl('native_welcome', ['_locale' => $locale]),
            'puzzles' => $this->generateUrl('puzzles', ['_locale' => $locale]),
            'add' => $profile !== null
                ? $this->generateUrl('puzzle_add', ['_locale' => $locale])
                : $this->generateUrl('native_sign_in_gate', ['_locale' => $locale, 'tab' => 'add']),
            // The Players page: the people side of the community with the rankings' moments - the navigation
            // rework's Community landing (docs/features/navigation/README.md D8) is not on main yet
            'community' => $this->generateUrl('players', ['_locale' => $locale]),
            'profile' => match (true) {
                $profile === null => $this->generateUrl('native_sign_in_gate', ['_locale' => $locale, 'tab' => 'profile']),
                self::startsOnTheYouPage($request) => $this->generateUrl('native_you', ['_locale' => $locale]),
                default => $this->generateUrl('player_profile', ['_locale' => $locale, 'playerId' => $profile->playerId]),
            },
            default => throw $this->createNotFoundException(),
        };

        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        // Signed in again after deleting an account (a sign-in starts every tab over from here): a later sign-out landing
        // on the guest Home must not claim a deletion (AccountDeletedNoticeCookie; apps only, the web never has it)
        if ($profile !== null && AccountDeletedNoticeCookie::isPresent($request) && PlatformDetector::fromRequest($request)->isNativeApp()) {
            AccountDeletedNoticeCookie::clear($request, $response);
        }

        return $response;
    }

    /**
     * The Profile tab's root for a signed-in player: the "You" page in shells with the native top bar (Jan 2026-12-05,
     * docs/features/mobile-apps/native-chrome.md "You page" - their ☰ sheet no longer holds the player's own items),
     * the own profile in older shells (their More page still does).
     */
    public static function startsOnTheYouPage(Request $request): bool
    {
        return PlatformDetector::requestHasBridgeComponent($request, 'top-bar');
    }

    /**
     * The chosen language (the player's, a guest's cookie - NativeLanguage), else the WebView's Accept-Language, else
     * English (also NativeShortcutController).
     */
    public static function localeFor(null|PlayerProfile $profile, Request $request): string
    {
        return NativeLanguage::chosen($profile, $request) ?? $request->getPreferredLanguage(self::LOCALES) ?? 'en';
    }
}
