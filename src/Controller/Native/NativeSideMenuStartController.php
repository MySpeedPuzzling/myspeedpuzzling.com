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
 * The address of the menu that is written into the apps (docs/features/mobile-apps/side-menu.md), like the tabs' (NativeTabController): it leads on
 * to the menu in the player's language. Kept for years - NativeContractTest.
 */
final class NativeSideMenuStartController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/native/side-menu',
        name: 'native_side_menu_start',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): RedirectResponse
    {
        $locale = NativeTabController::localeFor($this->retrieveLoggedUserProfile->getProfile(), $request);

        $response = $this->redirectToRoute('native_side_menu', ['_locale' => $locale]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
