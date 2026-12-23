<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Services\BorrowRequest\ResolveBorrowableFromOwner;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\CollectionOwnerSolves;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\ResolveCollectionDisplay;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SystemCollectionDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolveCollectionDisplay $resolveCollectionDisplay,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private ResolveListEstimates $resolveListEstimates,
        readonly private CollectionAccess $collectionAccess,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private CollectionOwnerSolves $collectionOwnerSolves,
        readonly private EventCollectionAccess $eventCollectionAccess,
        readonly private ResolveBorrowableFromOwner $resolveBorrowableFromOwner,
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/puzzle-kolekce/{playerId}',
            'en' => '/en/puzzle-collection/{playerId}',
            'es' => '/es/coleccion-puzzle/{playerId}',
            'ja' => '/ja/パズルコレクション/{playerId}',
            'fr' => '/fr/collection-puzzle/{playerId}',
            'de' => '/de/puzzle-sammlung/{playerId}',
        ],
        name: 'system_collection_detail',
    )]
    public function __invoke(Request $request, string $playerId, #[CurrentUser] null|UserInterface $user): Response
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('primary', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();
        $visibility = $player->puzzleCollectionVisibility;
        $collectionName = $this->translator->trans('collections.system_name');

        $isOwner = $player->playerId === $loggedPlayerProfile?->playerId;

        // Public, the owner, or a viewer the owner chose - everything else is the private page (fails closed)
        if ($this->collectionAccess->canView($player->playerId, null, $visibility, organizationId: null, organizationIsPublic: true) === false) {
            return $this->render('collections/private.html.twig', [
                'player' => $player,
                'collectionName' => $collectionName,
            ]);
        }

        $eventCollectionId = $request->query->getString('event_collection');
        $eventCollectionId = Uuid::isValid($eventCollectionId) ? strtolower($eventCollectionId) : null;

        $items = $this->getCollectionItems->byCollectionAndPlayer(null, $player->playerId);

        // The viewer's own times next to each item - always the
        // viewer's, also on somebody else's public collection
        // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
        $estimates = $this->resolveListEstimates->forViewer($loggedPlayerProfile, array_column($items, 'puzzleId'));

        $display = $this->resolveCollectionDisplay->forViewer(
            $loggedPlayerProfile,
            array_map(static fn (CollectionItemOverview $item): string => $item->puzzleId, $items),
        );

        $collectionOverview = new CollectionOverview(
            playerId: $playerId,
            collectionId: null,
            name: $collectionName,
            description: null,
            visibility: $visibility,
            icon: $player->collectionIcon,
            color: $player->collectionColor,
        );

        return $this->render('collections/detail.html.twig', [
            // Boxes with every puzzle here: one card each (docs/features/multi-box/README.md "As built: part 4")
            'full_boxes' => $this->getPuzzleBoxes->fullAmong(array_column($items, 'puzzleId')),
            'collection' => $collectionOverview,
            'items' => $items,
            'player' => $player,
            // The owner's lists: the badges on every card, and the owner's own menu
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($playerId),
            // A signed-in visitor's own lists: the wishlist heart that stands in for the owner's menu
            'viewer_puzzle_statuses' => $loggedPlayerProfile !== null && $loggedPlayerProfile->playerId !== $playerId
                ? $this->getUserPuzzleStatuses->byPlayerId($loggedPlayerProfile->playerId)
                : null,
            // The owner's solves for somebody who may know them (CollectionOwnerSolves) - null for everybody else
            'owner_solved' => $this->collectionOwnerSolves->forViewer($player, $loggedPlayerProfile, array_column($items, 'puzzleId')),
            // "Ask to borrow" on a favorite's cards
            'borrowable' => $this->resolveBorrowableFromOwner->forViewer($loggedPlayerProfile, $player->playerId, array_column($items, 'puzzleId')),
            'system_collection_id' => Collection::SYSTEM_ID,
            ...$display->templateParameters(),
            ...$this->resolvePuzzleListInsights->forViewer($loggedPlayerProfile, array_column($items, 'puzzleId'))->templateParameters(),
            'estimates' => $estimates,
            // "Shared with 4" for the owner, "Shared with you" for a chosen viewer
            'shared_with_count' => $isOwner && $visibility === CollectionVisibility::Shared
                ? $this->getCollectionViewers->countOf($player->playerId, null)
                : null,
            // "Add to event…" is free (docs/features/collections/event-collections.md): on the owner's own page while an event
            // takes their puzzles; `event_collection` is the one they came from
            'offers_events' => $isOwner && $this->eventCollectionAccess->addableBy($player->playerId, $eventCollectionId) !== [],
            'event_collection_id' => $isOwner ? $eventCollectionId : null,
            'shared_with_you' => $isOwner === false && $visibility === CollectionVisibility::Shared,
        ]);
    }
}
