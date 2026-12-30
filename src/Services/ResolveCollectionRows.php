<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetOrganizationLoanHistory;
use SpeedPuzzling\Web\Query\GetPlayerPuzzleTimes;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Results\OpenedCollection;
use SpeedPuzzling\Web\Services\BorrowRequest\ResolveBorrowableFromOwner;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Value\CollectionDisplayMode;
use Symfony\Component\HttpFoundation\Request;

/**
 * Everything the rows of a collection need (templates/collections/_rows.html.twig), for its page and for some of its rows
 * asked for later: a row says the same whichever of the two brings it.
 *
 * What the rows say hangs on the whole list also when only some of them are drawn (facts()): which boxes are complete here,
 * whether the rows can be ticked, and whether "solved by the owner" and the practice line are there at all - a list without a
 * single solve has neither.
 */
readonly final class ResolveCollectionRows
{
    public function __construct(
        private GetPuzzleBoxes $getPuzzleBoxes,
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private GetPlayerPuzzleTimes $getPlayerPuzzleTimes,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private GetOrganizationLoanHistory $getOrganizationLoanHistory,
        private CollectionAccess $collectionAccess,
        private CollectionOwnerSolves $collectionOwnerSolves,
        private ResolveCollectionDisplay $resolveCollectionDisplay,
        private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        private ResolveListEstimates $resolveListEstimates,
        private ResolveWishlistAvailability $resolveWishlistAvailability,
        private ResolveBorrowableFromOwner $resolveBorrowableFromOwner,
        private EventCollectionAccess $eventCollectionAccess,
        private WhoAddedPuzzles $whoAddedPuzzles,
    ) {
    }

    /**
     * @param list<string> $puzzleIds The whole list, also when only some rows are drawn
     */
    public function facts(OpenedCollection $opened, array $puzzleIds): CollectionRowFacts
    {
        $collection = $opened->collection;
        $owner = $opened->owner;
        $viewer = $opened->viewer;
        $isOwn = $opened->isOwn();
        $organizationId = $collection->organizationId;

        // An organization's collection shows the club's loans to its team, and nothing of the holder's lists to anybody (O7, O13)
        $isTeam = $this->collectionAccess->isTeam($organizationId);
        $looksAfter = $this->collectionAccess->looksAfter($collection->collectionId, $organizationId);
        $asksClub = $organizationId !== null && $viewer !== null && $looksAfter === false;
        $ownerStatuses = $organizationId === null
            ? $this->getUserPuzzleStatuses->ofOwnerFor($owner, $viewer?->playerId)
            : GetOrganizationCollectionLoans::noStatuses();

        return new CollectionRowFacts(
            isOwn: $isOwn,
            isTeam: $isTeam,
            looksAfter: $looksAfter,
            asksClub: $asksClub,
            fullBoxes: $this->getPuzzleBoxes->fullAmong($puzzleIds),
            ownerStatuses: $ownerStatuses,
            viewerStatuses: $viewer !== null && $isOwn === false ? $this->getUserPuzzleStatuses->byPlayerId($viewer->playerId) : null,
            // Never on an organization's collection: it would name the holder (O13)
            ownerSolved: $organizationId !== null ? null : ($this->collectionOwnerSolves->forViewer($owner, $viewer, $puzzleIds) ?: null),
            // Nobody but the owner learns them (docs/features/collections/types-and-look.md "The Wishlist type")
            wishlistAvailability: $isOwn && $collection->type?->countsAsWished() === true
                ? $this->resolveWishlistAvailability->forViewer($viewer, $owner->playerId, $puzzleIds, $ownerStatuses)
                : null,
            clubLoans: $organizationId !== null && $looksAfter ? $this->getOrganizationCollectionLoans->open($organizationId, self::librarianId($opened, $isTeam)) : [],
            // Practice: the owner's best time and attempts, for them alone
            practiceTimes: $isOwn && $collection->type?->showsPractice() === true
                ? ($this->getPlayerPuzzleTimes->forPuzzles($owner->playerId, $puzzleIds) ?: null)
                : null,
            clubLent: $organizationId !== null && $asksClub ? $this->getOrganizationCollectionLoans->lentOut($organizationId) : [],
            clubTimes: $organizationId !== null && $looksAfter ? $this->getOrganizationLoanHistory->times($organizationId, self::librarianId($opened, $isTeam)) : [],
            namesPeople: $isOwn || $looksAfter || $ownerStatuses->namesPeople() || ($collection->collectionId !== null
                && $this->collectionAccess->seesWhoAdded($owner->playerId, $collection->collectionId, $collection->visibility, $organizationId)),
        );
    }

    /**
     * A librarian is told less of the club's loans than the team
     */
    public static function librarianId(OpenedCollection $opened, bool $isTeam): null|string
    {
        return $isTeam ? null : $opened->viewer?->playerId;
    }

    /**
     * @param array<CollectionItemOverview> $items The rows to draw
     * @param null|CollectionDisplayMode $displayMode What the page they join was drawn with, null = the viewer's choice of now
     * @return array<string, mixed>
     */
    public function templateParameters(OpenedCollection $opened, CollectionRowFacts $facts, array $items, null|string $eventCollectionId, null|CollectionDisplayMode $displayMode = null): array
    {
        $collection = $opened->collection;
        $owner = $opened->owner;
        $viewer = $opened->viewer;
        $puzzleIds = array_column($items, 'puzzleId');
        $display = $this->resolveCollectionDisplay->forViewer($viewer, $puzzleIds, $displayMode);

        $canAdd = $facts->isOwn === false && $collection->collectionId !== null
            && $this->collectionAccess->canAdd($owner->playerId, $collection->collectionId, $collection->visibility, $collection->organizationId);
        $canRemoveAny = $canAdd
            && $this->collectionAccess->canRemove($owner->playerId, $collection->collectionId, $collection->visibility, addedByViewer: false, organizationId: $collection->organizationId);

        // "Add to event…" is free (docs/features/collections/event-collections.md): on the owner's own page while an event takes
        // their puzzles. Not from a list of puzzles the player does not have (CollectionType::mayBeAtHand())
        $offersEvents = $facts->isOwn && $collection->type?->mayBeAtHand() !== false
            && $this->eventCollectionAccess->addableBy($owner->playerId, $eventCollectionId) !== [];
        $canSelect = $facts->isOwn && $viewer?->activeMembership === true;
        // Asking favorites and followed organizations to lend is free as well (docs/features/wishlist-availability.md)
        $canAsk = $facts->wishlistAvailability !== null && ($facts->wishlistAvailability->owners !== [] || $facts->wishlistAvailability->organizations !== []);

        return [
            'collection' => $collection,
            'player' => $owner,
            'organization' => $opened->organization,
            'items' => $items,
            'row_facts' => $facts,
            'own_collection_page' => $facts->isOwn,
            'is_team' => $facts->isTeam,
            'looks_after' => $facts->looksAfter,
            'asks_club' => $facts->asksClub,
            // What the ticked rows can be used for: every action (a member), the event, the asking
            'can_select' => $canSelect,
            'offers_events' => $offersEvents,
            'can_ask' => $canAsk,
            'can_tick' => $canSelect || $offersEvents || $canAsk,
            // The event collection they came from
            'event_collection_id' => $facts->isOwn ? $eventCollectionId : null,
            'full_boxes' => $facts->fullBoxes,
            'puzzle_statuses' => $facts->ownerStatuses,
            'viewer_puzzle_statuses' => $facts->viewerStatuses,
            'owner_solved' => $facts->ownerSolved,
            'wishlist_availability' => $facts->wishlistAvailability,
            'club_loans' => $facts->clubLoans,
            'club_lent' => $facts->clubLent,
            'club_times' => $facts->clubTimes,
            // "My times" tells it already when it is on
            'practice_times' => $display->mode->showsTimes() ? null : $facts->practiceTimes,
            // "Ask to borrow" on a favorite's cards
            'borrowable' => $opened->organization === null && $collection->countsAsOwned()
                ? $this->resolveBorrowableFromOwner->forViewer($viewer, $owner->playerId, $puzzleIds)
                : null,
            // A chosen person who may add, and take off what they added or anything (docs/features/collections/types-and-look.md)
            'adds_here' => $canAdd,
            'removes_any' => $canRemoveAny,
            'who_added' => $this->whoAddedPuzzles->on($items, $owner->playerId, $collection->collectionId, $collection->visibility, $collection->organizationId),
            // The viewer's own times next to each item - always the viewer's, also on somebody else's public collection
            ...$display->templateParameters(),
            ...$this->resolvePuzzleListInsights->forRows($viewer, $puzzleIds)->templateParameters(),
            // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
            'estimates' => $this->resolveListEstimates->forViewer($viewer, $puzzleIds),
        ];
    }

    /**
     * `event_collection` of the address: the event collection the person came from to pick puzzles for it
     */
    public static function eventCollectionOf(Request $request): null|string
    {
        $id = $request->query->getString('event_collection');

        return Uuid::isValid($id) ? strtolower($id) : null;
    }
}
