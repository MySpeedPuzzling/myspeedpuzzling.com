<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtistClaims;
use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "For artists" (docs/features/artists/README.md "P4"): what an artist page shows and how artists get onto puzzles.
 * P6: "Request your artist page" and "Find your page" (then "This is me" on it); a signed-in player also sees the
 * pages they look after and their own claims and requests (two statements - guests none, so their HTML stays shared).
 */
final class ForArtistsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetArtistMaintainers $getArtistMaintainers,
        readonly private GetArtistClaims $getArtistClaims,
    ) {
    }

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
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $this->render('for-artists.html.twig', [
            'my_pages' => $player !== null ? $this->getArtistMaintainers->pagesOf($player->playerId) : [],
            'my_claims' => $player !== null ? $this->getArtistClaims->ofPlayer($player->playerId) : [],
        ]);
    }
}
