<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A link that opens the Home tab of the apps (universal link / App Link, NativeAppLinks::ROUTES - tab `home`): the App
 * Store's in-app event "Puzzled 2026" leads here (its deep link), the Home carries the Puzzled card - the player's own
 * on the Hub, the community's on a guest's welcome page (docs/features/puzzled-2026.md "Entry points").
 *
 * Locale-free, one redirect straight to the page in the visitor's language (Hotwire Native iOS 1.3.1 #274 reloads
 * redirect chains): a player's Hub; a guest of the apps their welcome page, a guest of the web (no app installed, or
 * an older Android app without this link) the homepage. Never cached, never indexed.
 */
final class AppHomeLinkController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/app/home',
        name: 'app_home_link',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): RedirectResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $locale = NativeTabController::localeFor($profile, $request);

        $url = match (true) {
            $profile !== null => $this->generateUrl('hub', ['_locale' => $locale]),
            PlatformDetector::fromRequest($request)->isNativeApp() => $this->generateUrl('native_welcome', ['_locale' => $locale]),
            default => $this->generateUrl('homepage', ['_locale' => $locale]),
        };

        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
