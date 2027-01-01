<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RegistrationStep;

/**
 * The registration card of an event that manages registration (docs/features/competitions-management/registration.md),
 * shown in place of the plain "I'm going" buttons (templates/_event_attendance.html.twig). Read with the attendance in
 * one statement (GetEventAttendance::forEvent()).
 */
readonly final class EventRegistration
{
    public function __construct(
        public RegistrationAvailability $availability,
        public null|int $capacity,
        // Rows holding a spot: everybody going (reserved, paid, and rows without a status)
        public int $spotsTaken,
        public int $waitlistedCount,
        public null|DateTimeImmutable $opensAt,
        public null|DateTimeImmutable $closesAt,
        // The zone the organiser typed the window in - the card shows the instants in it
        public string $timezone,
        public null|string $entryFeeText,
        public null|string $paymentInstructions,
        // The viewer's registration: null = the viewer holds no row of the event
        public null|RegistrationStatus $playerStatus = null,
        public null|int $playerWaitlistPosition = null,
        // Cancelling removes the viewer's own registration - an organiser's row is only let go of
        public bool $playerSelfJoined = false,
        // The organiser's list still has names nobody picked - picking yours works even when registration is closed
        public bool $hasListedNames = false,
        // People choose their rounds (registration.md "Per round") - null on every other event
        public null|RoundChoice $choice = null,
        // "Register without an account" is offered to whoever is not signed in (registration.md "Without an account")
        public bool $withoutAccount = false,
        /** @var list<OwnGuestRegistration> registered without the viewer's account, by its verified address */
        public array $ownGuestRegistrations = [],
        // The organiser's own questions with what the viewer answered - null: the event has none, or the viewer is not registered
        public null|PersonsRegistrationQuestions $ownQuestions = null,
        // The last day for changes of those answers is not over
        public bool $answersCanChange = false,
        // The event's card leads to "Your registration" (RegistrationPageIsLinked)
        public bool $isPageLinked = false,
        // Its pages keep their words and looks until 28 February 2027 (docs/TODO.md)
        public bool $isOnline = false,
        // Places of whole pairs and teams nobody has a name for yet - taken, and what waiting ones need besides their captain
        public int $freeTeamPlaces = 0,
        public int $awaitedTeamPlaces = 0,
    ) {
    }

    /** Of the event's number of places - with the ones kept for people a team does not know yet */
    public function placesTaken(): int
    {
        return $this->spotsTaken + $this->freeTeamPlaces;
    }

    /**
     * Full for the viewer, were they to register now. Where people choose their rounds a spot that got free belongs to
     * whoever waits (CompetitionRegistrationCounts::hasRoomPastTheWaitlist()).
     */
    public function isFull(): bool
    {
        $waitingBefore = $this->choice !== null ? $this->waitlistedCount + $this->awaitedTeamPlaces - ($this->isWaitlisted() ? 1 : 0) : 0;

        return $this->capacity !== null && $this->placesTaken() + $waitingBefore >= $this->capacity;
    }

    /**
     * The answers have something to say: they can be changed, or there are some. Not when the last day is over and nothing is
     * there - sixty days after the event they are deleted, and "Not answered" would be wrong.
     */
    public static function hasOwnAnswersToShow(null|PersonsRegistrationQuestions $questions, bool $canChange): bool
    {
        return $questions !== null && ($canChange ? $questions->theirs() !== [] : $questions->saidSomething());
    }

    /** The card leads to "Your registration" - once they have something there */
    public function hasPageOfItsOwn(): bool
    {
        return $this->isPageLinked && $this->isRegistered() && $this->isFirstTime() === false;
    }

    /** What the organisers still wait for, while it can be answered */
    public function openAnswers(): int
    {
        return $this->answersCanChange ? count($this->ownQuestions?->open() ?? []) : 0;
    }

    /**
     * "Not on the list?" - the card of somebody with nothing at the event yet: the name of the organiser's list the viewer
     * is connected to is not them
     */
    public function ofSomebodyNew(): self
    {
        return clone($this, [
            'playerStatus' => null,
            'playerWaitlistPosition' => null,
            'choice' => $this->choice !== null ? new RoundChoice($this->choice->rounds, letGoOf: $this->choice->ownChoices()) : null,
            'ownQuestions' => $this->ownQuestions?->ofSomebodyNew(),
        ]);
    }

    public function isOpen(): bool
    {
        return $this->availability === RegistrationAvailability::Open;
    }

    /** Open, and where people choose their rounds, with a round to choose - "Registration" at the top is coral only then */
    public function canRegister(): bool
    {
        return $this->isOpen() && ($this->choice === null || $this->choice->offeredCount() > 0);
    }

    public function isRegistered(): bool
    {
        return $this->playerStatus !== null;
    }

    /** Nothing of theirs at the event yet, where people choose their rounds no round: only then RegistrationQuestions are asked */
    public function isFirstTime(): bool
    {
        return $this->isRegistered() === false || $this->choice?->mine === [];
    }

    public function isWaitlisted(): bool
    {
        return $this->playerStatus === RegistrationStatus::Waitlisted;
    }

    /** What the button leading to the card says - no tick while they are in no round: it would say they are done */
    public function step(): RegistrationStep
    {
        return match (true) {
            $this->isWaitlisted() => RegistrationStep::Waitlisted,
            $this->isRegistered() && $this->choice?->mine !== [] => RegistrationStep::Registered,
            default => RegistrationStep::Register,
        };
    }

    public function isPaid(): bool
    {
        return $this->playerStatus === RegistrationStatus::Paid || $this->choice?->hasPaid() === true;
    }

    /** They paid and no place of theirs needs it: it counts for the next round they get (RoundPayments) */
    public function isPaidAhead(): bool
    {
        return ($this->choice->paidAhead ?? []) !== [];
    }

    /**
     * Width of the "spots taken" bar, 0-100.
     */
    public function takenPercent(): int
    {
        if ($this->capacity === null || $this->capacity <= 0) {
            return 0;
        }

        return (int) min(100, round($this->placesTaken() / $this->capacity * 100));
    }
}
