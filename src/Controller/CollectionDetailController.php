<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetDoneCollectionItems;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerPuzzleTimes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Services\BorrowRequest\ResolveBorrowableFromOwner;
use SpeedPuzzling\Web\Query\GetCollectionLibrarians;
use SpeedPuzzling\Web\Security\CollectionVoter;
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
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private ResolveBorrowableFromOwner $resolveBorrowableFromOwner,
        readonly private GetCollectionLibrarians $getCollectionLibrarians,
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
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
            $this->addFlash('warning', $this->translator->trans('flashes.collection_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        $player = $this->getPlayerProfile->byId($collection->player->id->toString());
        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();

        // The holder's own tools: never on an organization's collection, there the holder is one of its team (O3)
        $isOwner = $loggedPlayerProfile?->playerId === $collection->player->id->toString() && $collection->organization === null;

        // Public, the owner, or a viewer the owner chose - everything else is the private page (fails closed)
        $organization = $collection->organization;
        $organizationId = $organization?->id->toString();

        if ($this->collectionAccess->canView($collection->player->id->toString(), $collectionId, $collection->visibility, $organizationId, $organization?->isPubliclyVisible() ?? true) === false) {
            // An organization's collection: the private page would name its holder - it is simply not there (O13)
            if ($organization !== null) {
                $this->addFlash('warning', $this->translator->trans('flashes.collection_not_found'));

                return $this->redirectToRoute('msp_rating_ladder');
            }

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
            organizationId: $organizationId,
            organizationName: $organization?->name,
        );

        // Practice: the owner's best time and attempts, for them alone - "My times" tells it already when it is on
        $practiceTimes = $isOwner && $collection->type->showsPractice() && $display->mode->showsTimes() === false
            ? $this->getPlayerPuzzleTimes->forPuzzles($player->playerId, array_column($items, 'puzzleId'))
            : null;

        // An organization's collection shows the club's loans to its team, and nothing of the holder's lists to anybody (O7, O13)
        $isTeam = $organizationId !== null && $this->collectionAccess->isTeam($organizationId);
        // The team, and a librarian of this very collection (O23): add, remove, lend, take back, edit the look
        $looksAfter = $isTeam || ($organizationId !== null && $this->isGranted(CollectionVoter::LOOK_AFTER, $collection));
        // A librarian is told less of the club's loans than the team
        $librarianId = $isTeam ? null : $loggedPlayerProfile?->playerId;
        $puzzleStatuses = $organizationId === null
            ? $this->getUserPuzzleStatuses->byPlayerId($player->playerId)
            : GetOrganizationCollectionLoans::noStatuses();

        // A Wishlist collection: offers, who could lend and the own asks like on the built-in wishlist - for the owner
        // alone, nobody else learns them (docs/features/collections/types-and-look.md "The Wishlist type")
        $wishlistAvailability = $isOwner && $collection->type->countsAsWished()
            ? $this->resolveWishlistAvailability->forViewer($loggedPlayerProfile, $player->playerId, array_column($items, 'puzzleId'), $puzzleStatuses)
            : null;

        $ownerId = $collection->player->id->toString();
        $canAdd = $isOwner === false && $this->collectionAccess->canAdd($ownerId, $collection->id->toString(), $collection->visibility, $organizationId);
        $isOrganizations = $organization !== null;

        return $this->render('collections/detail.html.twig', [
            // Boxes with every puzzle here: one card each (docs/features/multi-box/README.md "As built: part 4")
            'full_boxes' => $this->getPuzzleBoxes->fullAmong(array_column($items, 'puzzleId')),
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
            'viewer_puzzle_statuses' => $loggedPlayerProfile !== null && ($isOrganizations || $loggedPlayerProfile->playerId !== $player->playerId)
                ? $this->getUserPuzzleStatuses->byPlayerId($loggedPlayerProfile->playerId)
                : null,
            // The owner's solves for somebody who may know them (CollectionOwnerSolves) - null for everybody else
            // Never on an organization's collection: it would name the holder (O13)
            'owner_solved' => $isOrganizations ? null : $this->collectionOwnerSolves->forViewer($player, $loggedPlayerProfile, array_column($items, 'puzzleId')),
            // "Ask to borrow" on a favorite's cards
            'borrowable' => $isOrganizations === false && $collection->type->countsAsOwned()
                ? $this->resolveBorrowableFromOwner->forViewer($loggedPlayerProfile, $ownerId, array_column($items, 'puzzleId'))
                : null,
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
            'removes_any' => $canAdd && $this->collectionAccess->canRemove($ownerId, $collection->id->toString(), $collection->visibility, addedByViewer: false, organizationId: $organizationId),
            'who_added' => $this->whoAddedPuzzles->on($items, $ownerId, $collection->id->toString(), $collection->visibility, $organizationId),
            'shared_with_you' => $isOwner === false && $looksAfter === false && $collection->visibility === CollectionVisibility::Shared,
            // docs/features/collections/organization-collections.md: the organization in place of the holder, the team's tools
            'organization' => $organization,
            'is_team' => $isTeam,
            'looks_after' => $looksAfter,
            // The team's own line about its librarians; a librarian is told they are one, never who else is
            'librarian_count' => $isTeam ? count($this->getCollectionLibrarians->ofCollection($collection->id->toString())) : 0,
            // Lent from here and taken off since: no card shows them, their return is recorded below the list
            'lent_off_the_list' => $looksAfter && $organizationId !== null
                ? $this->getOrganizationCollectionLoans->takenOffWhileOut($organizationId, $collection->id->toString(), $librarianId)
                : [],
            'is_holder' => $isOrganizations && $loggedPlayerProfile?->playerId === $player->playerId,
            // Who has what since when, and the note: for whoever records the return, never for a member or a guest (O24)
            'club_loans' => $organizationId !== null && $looksAfter ? $this->getOrganizationCollectionLoans->open($organizationId, $librarianId) : [],
            // Anybody else signed in asks the club to lend (O14)
            'asks_club' => $isOrganizations && $loggedPlayerProfile !== null && $looksAfter === false,
            // What the club has lent out now: shown as lent out, not askable (O14)
            'club_lent' => $organizationId !== null && $loggedPlayerProfile !== null && $looksAfter === false
                ? $this->getOrganizationCollectionLoans->lentOut($organizationId)
                : [],
        ]);
    }
}
