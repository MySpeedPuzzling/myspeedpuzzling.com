<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionViewers;

/**
 * An event's collection and what one viewer may do with it (docs/features/collections/event-collections.md). The methods
 * below are THE rule - who may see it, who may add - and nobody else decides it again. Loaded by
 * EventCollectionAccess, for a viewer whose id was given (null = a guest).
 */
readonly final class EventCollectionView
{
    public function __construct(
        public string $collectionId,
        /** Exactly one of the two is set: the collection of one event, or of a whole series */
        public null|string $competitionId,
        public null|string $seriesId,
        /** Its event or series, as a page links it */
        public CompetitionReference $home,
        public bool $isOnline,
        public bool $enabled,
        public EventCollectionAdders $whoCanAdd,
        public EventCollectionViewers $whoCanSee,
        public bool $isPubliclyVisible,
        /** Every date is over: the list stays, adding is closed */
        public bool $isOver,
        public null|string $viewerId,
        /** May edit the event (CompetitionEditVoter) or its series - an admin too */
        public bool $isOrganiser,
        public bool $isGoing,
        public bool $isChosen,
        /** Was going and is not any more - their puzzles are shown to nobody else meanwhile */
        public bool $hasLeft,
        /** Stands by name in the public list of participants - a private profile brings puzzles by name then */
        public bool $isListed = false,
    ) {
    }

    /**
     * Nobody sees it on an event they can not see; whoever can add also sees it - after the adding closed, too.
     */
    public function canSee(): bool
    {
        if ($this->enabled === false) {
            return false;
        }

        if ($this->isOrganiser) {
            return true;
        }

        if ($this->isPubliclyVisible === false) {
            return false;
        }

        return $this->isAmongAdders() || match ($this->whoCanSee) {
            EventCollectionViewers::Everybody => true,
            EventCollectionViewers::Attendees => $this->isGoing,
            EventCollectionViewers::Chosen => $this->isChosen,
        };
    }

    public function canAdd(): bool
    {
        return $this->viewerId !== null
            && $this->isOver === false
            && $this->canSee()
            && $this->isAmongAdders();
    }

    /**
     * Attendees add and this viewer is not one yet (or is a guest, who may be one): "I'm going" comes first
     */
    public function canAddOnceGoing(): bool
    {
        return $this->canSee()
            && $this->isOver === false
            && $this->whoCanAdd === EventCollectionAdders::Attendees
            && $this->isAmongAdders() === false;
    }

    /**
     * Does a page show this viewer the button "Add puzzles"? Also before "I'm going" - but a guest signs in first
     */
    public function offersAdding(): bool
    {
        return $this->canAdd() || ($this->viewerId !== null && $this->canAddOnceGoing());
    }

    /**
     * Only some people may see it - a page that shows it must never be shared by a cache
     */
    public function isLimited(): bool
    {
        return $this->whoCanSee !== EventCollectionViewers::Everybody || $this->isPubliclyVisible === false;
    }

    private function isAmongAdders(): bool
    {
        return $this->isOrganiser || match ($this->whoCanAdd) {
            EventCollectionAdders::Organisers => false,
            EventCollectionAdders::Chosen => $this->isChosen,
            EventCollectionAdders::Attendees => $this->isGoing,
            EventCollectionAdders::Everybody => $this->viewerId !== null,
        };
    }
}
