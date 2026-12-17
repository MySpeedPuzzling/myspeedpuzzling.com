<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetDoneCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerPuzzleTimes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\CollectionOwnerSolves;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\ResolveCollectionDisplay;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\ResolveWishlistAvailability;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WhoAddedPuzzles;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CollectionDetailController extends AbstractController
{
    public function __construct(
        readonly private GetCollectionItems $getCollectionItems,
        readonly private CollectionRepository $collectionRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolveCollectionDisplay $resolveCollectionDisplay,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private ResolveListEstimates $resolveListEstimates,
        readonly private CollectionAccess $collectionAccess,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private CollectionOwnerSolves $collectionOwnerSolves,
        readonly private GetPlayerPuzzleTimes $getPlayerPuzzleTimes,
        readonly private GetDoneCollectionItems $getDoneCollectionItems,
        readonly private EventCollectionAccess $eventCollectionAccess,
        readonly private ResolveWishlistAvailability $resolveWishlistAvailability,
        readonly private WhoAddedPuzzles $whoAddedPuzzles,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}',
            'en' => '/en/collection/{collectionId}',
            'es' => '/es/coleccion/{collectionId}',
            'ja' => '/ja/コレクション/{collectionId}',
            'fr' => '/fr/collection/{collectionId}',
            'de' => '/de/sammlung/{collectionId}',
        ],
        name: 'collection_detail',
    )]
    public function __invoke(Request $request, string $collectionId, #[CurrentUser] null|UserInterface $user): Response
    {
        try {
            $collection = $this->collectionRepository->get($collectionId);
        } catch (CollectionNotFound) {
            $this->addFlash('primary', $this->translator->trans('flashes.collection_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        $player = $this->getPlayerProfile->byId($collection->player->id->toString());
        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();

        $isOwner = $loggedPlayerProfile?->playerId === $collection->player->id->toString();

        // Public, the owner, or a viewer the owner chose - everything else is the private page (fails closed)
        if ($this->collectionAccess->canView($collection->player->id->toString(), $collectionId, $collection->visibility) === false) {
            return $this->render('collections/private.html.twig', [
                'player' => $player,
                'collectionName' => $collection->name,
            ]);
        }

        $eventCollectionId = $request->query->getString('event_collection');
        $eventCollectionId = Uuid::isValid($eventCollectionId) ? strtolower($eventCollectionId) : null;

        $items = $this->getCollectionItems->byCollectionAndPlayer($collectionId, $player->playerId);

        // The viewer's own times next to each item - always the
        // viewer's, also on somebody else's public collection
        // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
        $estimates = $this->resolveListEstimates->forViewer($loggedPlayerProfile, array_column($items, 'puzzleId'));

        $display = $this->resolveCollectionDisplay->forViewer(
            $loggedPlayerProfile,
            array_map(static fn (CollectionItemOverview $item): string => $item->puzzleId, $items),
        );

        $collectionOverview = new CollectionOverview(
            playerId: $collection->player->id->toString(),
            collectionId: $collection->id->toString(),
            name: $collection->name,
            description: $collection->description,
            visibility: $collection->visibility,
            type: $collection->type,
            icon: $collection->icon,
            color: $collection->color,
        );

        // Practice: the owner's best time and attempts, for them alone - "My times" tells it already when it is on
        $practiceTimes = $isOwner && $collection->type->showsPractice() && $display->mode->showsTimes() === false
            ? $this->getPlayerPuzzleTimes->forPuzzles($player->playerId, array_column($items, 'puzzleId'))
            : null;

        $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($player->playerId);

        // A Wishlist collection: offers, who could lend and the own asks like on the built-in wishlist - for the owner
        // alone, nobody else learns them (docs/features/collections/types-and-look.md "The Wishlist type")
        $wishlistAvailability = $isOwner && $collection->type->countsAsWished()
            ? $this->resolveWishlistAvailability->forViewer($loggedPlayerProfile, $player->playerId, array_column($items, 'puzzleId'), $puzzleStatuses)
            : null;

        $ownerId = $collection->player->id->toString();
        $canAdd = $isOwner === false && $this->collectionAccess->canAdd($ownerId, $collection->id->toString(), $collection->visibility);

        return $this->render('collections/detail.html.twig', [
            'collection' => $collectionOverview,
            'items' => $items,
            'practice_times' => $practiceTimes,
            // An empty To do list says "all done" - to its owner only (Component\Collections\DoneSection)
            'has_done_items' => $isOwner && $items === [] && $collection->type->keepsDone()
                && $this->getDoneCollectionItems->ofSignedInOwner($collectionId, $player->playerId) !== [],
            'player' => $player,
            // The owner's lists: the badges on every card, and the owner's own menu
            'puzzle_statuses' => $puzzleStatuses,
            'wishlist_availability' => $wishlistAvailability,
            // A signed-in visitor's own lists: the wishlist heart that stands in for the owner's menu
            'viewer_puzzle_statuses' => $loggedPlayerProfile !== null && $loggedPlayerProfile->playerId !== $player->playerId
                ? $this->getUserPuzzleStatuses->byPlayerId($loggedPlayerProfile->playerId)
                : null,
            // The owner's solves for somebody who may know them (CollectionOwnerSolves) - null for everybody else
            'owner_solved' => $this->collectionOwnerSolves->forViewer($player, $loggedPlayerProfile, array_column($items, 'puzzleId')),
            'system_collection_id' => Collection::SYSTEM_ID,
            ...$display->templateParameters(),
            ...$this->resolvePuzzleListInsights->forViewer($loggedPlayerProfile, array_column($items, 'puzzleId'))->templateParameters(),
            'estimates' => $estimates,
            // "Shared with 4" for the owner, "Shared with you" for a chosen viewer
            'shared_with_count' => $isOwner && $collection->visibility === CollectionVisibility::Shared
                ? $this->getCollectionViewers->countOf($collection->player->id->toString(), $collectionId)
                : null,
            // "Add to event…" is free (docs/features/collections/event-collections.md): on the owner's own page while an event
            // takes their puzzles; `event_collection` is the one they came from
            // Not from a list of puzzles the player does not have (CollectionType::mayBeAtHand())
            'offers_events' => $isOwner && $collection->type->mayBeAtHand() && $this->eventCollectionAccess->addableBy($player->playerId, $eventCollectionId) !== [],
            'event_collection_id' => $isOwner ? $eventCollectionId : null,
            // A chosen person who may add, and take off what they added or anything (docs/features/collections/types-and-look.md)
            'adds_here' => $canAdd,
            'removes_any' => $canAdd && $this->collectionAccess->canRemove($ownerId, $collection->id->toString(), $collection->visibility, addedByViewer: false),
            'who_added' => $this->whoAddedPuzzles->on($items, $ownerId, $collection->id->toString(), $collection->visibility),
            'shared_with_you' => $isOwner === false && $collection->visibility === CollectionVisibility::Shared,
        ]);
    }
}
