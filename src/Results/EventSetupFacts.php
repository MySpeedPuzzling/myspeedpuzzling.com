<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use SpeedPuzzling\Web\Value\RegistrationAvailability;

/**
 * What is set up around an event's rounds (GetEventSetupFacts) - its organiser's Overview and More say it in words
 * beside the way there.
 */
readonly final class EventSetupFacts
{
    public function __construct(
        // On the list and going (CompetitionParticipantGoing)
        public int $participants,
        // Null = people do not register here
        public null|RegistrationAvailability $registration,
        public null|int $capacity,
        // Null = full names
        public null|ParticipantNamesShown $participantNames,
        public int $referees,
        public int $pageSections,
        public int $hiddenPageSections,
        public int $officialPhotos,
        public int $displays,
    ) {
    }
}
