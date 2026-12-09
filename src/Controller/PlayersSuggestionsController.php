<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Suggested for you" on the Community page (docs/features/players-page/README.md, stream S6), loaded into the page's
 * frame right after it is shown (players/_suggestions_frame.html.twig): GetSuggestedPlayers costs 25-45 ms for every
 * signed-in render (production 2026-12-09), and the page no longer waits for it. `?return=` is the page the frame sits
 * on - where Favorite comes back to (ReturnUrl, never this URL).
 *
 * Personal (blocks, favorites, the viewer's own results): never shared-cached - a guest gets the empty frame.
 */
final class PlayersSuggestionsController extends AbstractController
{
    public const string FRAME_ID = 'players-suggestions-frame';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzleri/navrhy',
            'en' => '/en/puzzlers/suggested',
            'es' => '/es/jugadores/sugeridos',
            'ja' => '/ja/プレイヤー/おすすめ',
            'fr' => '/fr/joueurs/suggestions',
            'de' => '/de/puzzler/vorschlaege',
        ],
        name: 'players_suggestions',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'));

        $response = $this->render('players/suggestions_frame.html.twig', [
            'frame_id' => self::FRAME_ID,
            'signed_in' => $this->retrieveLoggedUserProfile->getProfile() !== null,
            'return_path' => $return === null ? $this->generateUrl('players') : (string) $return,
        ]);

        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->setPrivate();

        return $response;
    }
}
