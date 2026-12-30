<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\ResolveSolvedRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SolvedWindow;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SolvedPuzzlesDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private SolvedWindow $solvedWindow,
        readonly private ResolveSolvedRows $resolveSolvedRows,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/vyresene-puzzle/{playerId}',
            'en' => '/en/solved-puzzles/{playerId}',
            'es' => '/es/puzzles-resueltos/{playerId}',
            'ja' => '/ja/解決済みパズル/{playerId}',
            'fr' => '/fr/puzzles-resolus/{playerId}',
            'de' => '/de/geloeste-puzzles/{playerId}',
        ],
        name: 'solved_puzzles_detail',
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();
        $visibility = $player->solvedPuzzlesVisibility;
        $collectionName = $this->translator->trans('solved_puzzles.name');

        // Check visibility permissions
        if ($visibility !== CollectionVisibility::Public && $playerId !== $loggedPlayerProfile?->playerId) {
            return $this->render('solved_puzzles/private.html.twig', [
                'player' => $player,
                'collectionName' => $collectionName,
            ]);
        }

        $rows = $this->solvedWindow->rowsOf($player->playerId, $player->playerId === $loggedPlayerProfile?->playerId, $request);

        return $this->render('solved_puzzles/detail.html.twig', [
            ...$this->resolveSolvedRows->templateParameters($player, $loggedPlayerProfile, $rows->items),
            ...$rows->templateParameters(),
        ], $rows->answer());
    }
}
