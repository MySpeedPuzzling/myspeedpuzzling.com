<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Results\EventSpot;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * What somebody new gets at an event that manages registration (docs/features/competitions-management/registration.md):
 * a reserved spot, or the end of the waitlist when it is full. The caller holds the event's participants lock and checked
 * that the event is publicly visible.
 */
readonly final class EventSpots
{
    public function __construct(
        private CountCompetitionRegistrations $countCompetitionRegistrations,
    ) {
    }

    /**
     * @throws RegistrationNotOpen
     */
    public function forSomebodyNew(Competition $competition, DateTimeImmutable $now): EventSpot
    {
        $availability = $competition->registrationAvailability($now, true);

        if ($availability !== RegistrationAvailability::Open) {
            throw new RegistrationNotOpen($availability);
        }

        // Somebody new holds no row that counts yet: none self-joined, a soft-deleted one is not counted, and an
        // organiser's row they let go of keeps holding its spot for the organiser
        $counts = $this->countCompetitionRegistrations->of($competition->id->toString());

        return $counts->isFull($competition->capacity)
            ? new EventSpot(RegistrationStatus::Waitlisted, $counts->waitlisted + 1)
            : new EventSpot(RegistrationStatus::Reserved);
    }
}
