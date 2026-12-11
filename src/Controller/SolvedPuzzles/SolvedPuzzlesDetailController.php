<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SolvedPuzzlesDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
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
    public function __invoke(string $playerId, #[CurrentUser] null|UserInterface $user): Response
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('primary', $this->translator->trans('flashes.player_not_found'));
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

        $items = $this->getPlayerSolvedPuzzles->allByPlayerId($player->playerId);

        $collectionOverview = new CollectionOverview(
            playerId: $playerId,
            collectionId: null,
            name: $collectionName,
            description: $this->translator->trans('solved_puzzles.description'),
            visibility: $visibility,
        );

        $isOwnProfile = $loggedPlayerProfile !== null && $loggedPlayerProfile->playerId === $player->playerId;

        return $this->render('solved_puzzles/detail.html.twig', [
            'collection' => $collectionOverview,
            'items' => $items,
            'player' => $player,
            'isOwnProfile' => $isOwnProfile,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($player->playerId),
            ...$this->resolvePuzzleListInsights->forViewer($loggedPlayerProfile, array_column($items, 'puzzleId'))->templateParameters(),
        ]);
    }
}
