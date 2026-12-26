<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkPreview;
use SpeedPuzzling\Web\Value\PlayerResultsAddress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Every result of one player with the search, the filters and the order (docs/features/player-results-page.md). Until
 * December 2026 this list was the end of the profile; an old filtered address leads here (PlayerResultsAddress).
 */
final class PlayerResultsController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetProfileCardFacts $getProfileCardFacts,
        readonly private ProfileLinkPreview $profileLinkPreview,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/vysledky-hrace/{playerId}',
            'en' => '/en/player-results/{playerId}',
            'es' => '/es/resultados-jugador/{playerId}',
            'ja' => '/ja/プレイヤー記録/{playerId}',
            'fr' => '/fr/resultats-joueur/{playerId}',
            'de' => '/de/spieler-ergebnisse/{playerId}',
        ],
        name: 'player_results',
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        // PlayerNotFound extends NotFoundHttpException and bubbles up as 404 - also for a player the viewer blocked
        $player = $this->getPlayerProfile->byId($playerId);

        // The player's own privacy setting, never the viewer's - the same preview as the profile's
        $cardFacts = $this->getProfileCardFacts->ofProfile($player);

        return $this->render('player_results.html.twig', [
            'player' => $player,
            'link_card_url' => $this->profileLinkPreview->cardUrl($cardFacts, $request->getLocale()),
            // Search engines may keep the plain address of a list with something in it, never a filtered one
            'is_indexable' => PlayerResultsAddress::isAskedForBy($request) === false && $cardFacts->isPrivate === false && $cardFacts->isNewcomer() === false,
        ]);
    }
}
