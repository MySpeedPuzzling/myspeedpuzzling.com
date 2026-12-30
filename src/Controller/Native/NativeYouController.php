<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Query\GetMyNumbers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The "You" page - the Profile tab's root in shells with the native top bar (`top-bar`, Jan's pick 2026-12-05 "Variant C",
 * docs/features/mobile-apps/native-chrome.md "You page"): the player's card with their numbers (opens the own public
 * profile, pushed on the Profile tab), the player's own items of the web avatar dropdown (_account_menu_items.html.twig)
 * as four shortcuts and lines in groups, Log out. The ☰ sheet keeps everything else. An ordinary page, never a modal: a tab's first screen cannot be one.
 *
 * Reached from the tab's start URL (NativeTabController) and the Profile tab's sign-in gate once signed in
 * (NativeSignInGateController). A guest is sent to that gate. Apps only (a web browser gets 404). Not for search engines.
 */
#[OnlyInNativeApp]
final class NativeYouController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetMyNumbers $getMyNumbers,
    ) {
    }

    #[Route(
        path: '/native/{_locale}/you',
        name: 'native_you',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(string $_locale): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('native_sign_in_gate', ['_locale' => $_locale, 'tab' => 'profile']);
        }

        $response = $this->render('native/you.html.twig', ['numbers' => $this->getMyNumbers->of($player)]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
