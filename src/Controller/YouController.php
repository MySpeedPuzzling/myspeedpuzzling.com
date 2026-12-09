<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The web's "You" page - the phone tab bar's Me (docs/features/home-feed/phase-1b-navigation.md "The web You page"):
 * the player card, the player's own items in four groups (the desktop avatar panel's list, _account_menu_items.html.twig)
 * and Log out, on the apps' You page template (you.html.twig). The paths are the apps' tab words (cs `/muj-prehled`: "já"
 * would be `/ja`, the Japanese homepage). A guest signs in first and comes back (the entry point's `return`). Not for
 * search engines (meta, header, robots.txt).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class YouController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/muj-prehled',
            'en' => '/en/me',
            'es' => '/es/yo',
            'ja' => '/ja/マイページ',
            'fr' => '/fr/moi',
            'de' => '/de/ich',
        ],
        name: 'you',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if ($this->retrieveLoggedUserProfile->getProfile() === null) {
            return $this->redirectToRoute('homepage');
        }

        $response = $this->render('you.html.twig');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
