<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The start URL of each native tab (docs/features/mobile-apps/README.md D4): locale-free, so the server picks the
 * language (the player's profile, else the WebView's Accept-Language, else English) and the destination - which can
 * change without a store release. Always a single redirect straight to the final page (Hotwire Native iOS 1.3.1 #274
 * reloads redirect chains).
 */
final class NativeTabController extends AbstractController
{
    public const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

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
    public function __invoke(string $tab, Request $request): RedirectResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $locale = $profile !== null && in_array($profile->locale, self::LOCALES, true)
            ? $profile->locale
            : ($request->getPreferredLanguage(self::LOCALES) ?? 'en');

        $url = match ($tab) {
            'home' => $profile !== null
                ? $this->generateUrl('hub', ['_locale' => $locale])
                : $this->generateUrl('native_welcome', ['_locale' => $locale]),
            'puzzles' => $this->generateUrl('puzzles', ['_locale' => $locale]),
            'add' => $profile !== null
                ? $this->generateUrl('puzzle_add', ['_locale' => $locale])
                : $this->signInThen($this->generateUrl('puzzle_add', ['_locale' => $locale])),
            // The Players page: the people side of the community with the rankings' moments - the navigation
            // rework's Community landing (docs/features/navigation/README.md D8) is not on main yet
            'community' => $this->generateUrl('players', ['_locale' => $locale]),
            'profile' => $profile !== null
                ? $this->generateUrl('player_profile', ['_locale' => $locale, 'playerId' => $profile->playerId])
                : $this->signInThen($this->generateUrl('my_profile', ['_locale' => $locale])),
            default => throw $this->createNotFoundException(),
        };

        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    private function signInThen(string $path): string
    {
        $returnUrl = ReturnUrl::tryFrom($path);

        return $this->generateUrl('login', $returnUrl !== null ? ['return' => $returnUrl->path] : []);
    }
}
