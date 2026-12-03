<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The home-screen quick actions of the apps (long press on the icon - docs/features/mobile-apps/links-and-quick-
 * actions.md): each opens a locale-free `/native/shortcut/{name}` in the tab the path configuration names
 * (NativePathConfiguration, property `tab`), and this redirects once to the page in the player's language - so the
 * destinations change without a store release, like the tab start URLs (NativeTabController).
 *
 * The four names are compiled into the apps (iOS Info.plist UIApplicationShortcutItems, Android dynamic shortcuts):
 * never rename one. Signed out, the ones that need an account land on the Add tab's sign-in gate - Stopwatch and Scan
 * with their own words there (`for`), and back on their own page after signing in.
 */
final class NativeShortcutController extends AbstractController
{
    /** Shortcut => the app tab it opens in. */
    public const array TABS = [
        'add' => 'add',
        'stopwatch' => 'add',
        'scan' => 'puzzles',
        'search' => 'puzzles',
    ];

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/native/shortcut/{name}',
        name: 'native_shortcut',
        requirements: ['name' => 'add|stopwatch|scan|search'],
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(string $name, Request $request): RedirectResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $locale = NativeTabController::localeFor($profile, $request);
        $gate = fn (null|string $for = null): string => $this->generateUrl('native_sign_in_gate', array_filter([
            '_locale' => $locale,
            'tab' => 'add',
            'for' => $for,
        ]));

        $url = match ($name) {
            'add' => $profile !== null ? $this->generateUrl('puzzle_add', ['_locale' => $locale]) : $gate(),
            'stopwatch' => $profile !== null ? $this->generateUrl('stopwatch', ['_locale' => $locale]) : $gate(NativeSignInGateController::FOR_STOPWATCH),
            // The scanner page opens the camera at once (multiscan, `autostart`): scan a box, then pick what to do
            'scan' => $profile !== null ? $this->generateUrl('multiscan', ['_locale' => $locale]) : $gate(NativeSignInGateController::FOR_SCAN),
            'search' => $this->generateUrl('puzzles', ['_locale' => $locale]),
            default => throw $this->createNotFoundException(),
        };

        // One redirect straight to the final page (Hotwire Native iOS 1.3.1 #274 reloads redirect chains)
        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
