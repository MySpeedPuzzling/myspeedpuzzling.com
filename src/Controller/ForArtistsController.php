<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "For artists" (docs/features/artists/README.md "P4"): what an artist page shows and how artists get onto puzzles.
 * Claiming a page (P6) adds its button to this page.
 */
final class ForArtistsController extends AbstractController
{
    #[Route(
        path: [
            'cs' => '/pro-umelce',
            'en' => '/en/for-artists',
            'es' => '/es/para-artistas',
            'ja' => '/ja/アーティスト向け',
            'fr' => '/fr/pour-artistes',
            'de' => '/de/fuer-kuenstler',
        ],
        name: 'for_artists',
    )]
    public function __invoke(): Response
    {
        return $this->render('for-artists.html.twig');
    }
}
