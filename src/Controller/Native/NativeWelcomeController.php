<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\HomepageStatistics;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' Home tab for a guest (docs/features/mobile-apps/README.md phase 1): what MySpeedPuzzling is, sign in,
 * create an account, or browse without one (App Store 5.1.1: guests can use the app). A signed-in player goes to
 * their hub. Not for search engines (noindex, robots.txt disallows /native/).
 */
final class NativeWelcomeController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private HomepageStatistics $homepageStatistics,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/native/cs/vitejte',
            'en' => '/native/en/welcome',
            'es' => '/native/es/bienvenida',
            'ja' => '/native/ja/ようこそ',
            'fr' => '/native/fr/bienvenue',
            'de' => '/native/de/willkommen',
        ],
        name: 'native_welcome',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if ($this->retrieveLoggedUserProfile->getProfile() !== null) {
            return $this->redirectToRoute('hub');
        }

        $response = $this->render('native/welcome.html.twig', [
            'statistics' => $this->homepageStatistics->all(),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
