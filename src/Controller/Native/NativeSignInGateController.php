<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The guest root of the apps' Add and Profile tabs (docs/features/mobile-apps/README.md): why this tab needs an
 * account, "Sign in" and "Create an account". A tab root must be an ordinary page - a redirect to /login made the
 * tab's first screen a modal over nothing ("Error loading page" once it was closed).
 *
 * Signing in from here returns to /refresh_historical_location (NativeHistoricalLocationController): the modal closes,
 * the tab reloads this page, and for a signed-in player it is one redirect straight to the real page (Hotwire Native
 * iOS 1.3.1 #274 reloads redirect chains).
 */
final class NativeSignInGateController extends AbstractController
{
    public const array TABS = ['add', 'profile'];

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/native/cs/prihlaseni/{tab}',
            'en' => '/native/en/sign-in/{tab}',
            'es' => '/native/es/iniciar-sesion/{tab}',
            'ja' => '/native/ja/ログイン/{tab}',
            'fr' => '/native/fr/connexion/{tab}',
            'de' => '/native/de/anmelden/{tab}',
        ],
        name: 'native_sign_in_gate',
        requirements: ['tab' => 'add|profile'],
        methods: ['GET'],
    )]
    public function __invoke(string $tab): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null) {
            return $tab === 'add'
                ? $this->redirectToRoute('puzzle_add')
                : $this->redirectToRoute('player_profile', ['playerId' => $profile->playerId]);
        }

        $response = $this->render('native/sign_in_gate.html.twig', [
            'tab' => $tab,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
