<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UnsolvedPuzzlesDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetBorrowedPuzzles $getBorrowedPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private ResolveListEstimates $resolveListEstimates,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/neposlkadane-puzzle/{playerId}',
            'en' => '/en/unsolved-puzzles/{playerId}',
            'es' => '/es/puzzles-sin-resolver/{playerId}',
            'ja' => '/ja/未解決パズル/{playerId}',
            'fr' => '/fr/puzzles-non-resolus/{playerId}',
            'de' => '/de/ungeloeste-puzzles/{playerId}',
        ],
        name: 'unsolved_puzzles_detail',
    )]
    public function __invoke(string $playerId, #[CurrentUser] null|UserInterface $user): Response
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();
        $visibility = $player->unsolvedPuzzlesVisibility;
        $collectionName = $this->translator->trans('unsolved_puzzles.name');

        // Check visibility permissions
        if ($visibility !== CollectionVisibility::Public && $playerId !== $loggedPlayerProfile?->playerId) {
            return $this->render('unsolved_puzzles/private.html.twig', [
                'player' => $player,
                'collectionName' => $collectionName,
            ]);
        }

        $collectionItems = $this->getUnsolvedPuzzles->byPlayerId($player->playerId);
        $borrowedItems = $this->getBorrowedPuzzles->unsolvedByHolderId($player->playerId);

        // Merge arrays with borrowed items first
        $items = array_merge($borrowedItems, $collectionItems);

        $collectionOverview = new CollectionOverview(
            playerId: $playerId,
            collectionId: null,
            name: $collectionName,
            // It says "you": the owner's page only
            description: $playerId === $loggedPlayerProfile?->playerId ? $this->translator->trans('unsolved_puzzles.description') : null,
            visibility: $visibility,
        );

        return $this->render('unsolved_puzzles/detail.html.twig', [
            'collection' => $collectionOverview,
            'items' => $items,
            'player' => $player,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($player->playerId),
            ...$this->resolvePuzzleListInsights->forRows($loggedPlayerProfile, array_column($items, 'puzzleId'))->templateParameters(),
            // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
            'estimates' => $this->resolveListEstimates->forViewer($loggedPlayerProfile, array_column($items, 'puzzleId')),
        ]);
    }
}
