<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EventCollectionAdders;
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
        // Who adds to its collection of puzzles people bring - null = it has none turned on of its own
        public null|EventCollectionAdders $collectionAdders = null,
        // Its series has one turned on - an edition without its own shows that
        public bool $seriesHasCollection = false,
        // Its organisation has an online venue - people check in there on the day
        public bool $hasOnlineVenue = false,
        // People waiting there for a host's answer
        public int $checkInsWaiting = 0,
        // Its divisions (CompetitionDivision) - 0 = everybody in one ranking
        public int $divisions = 0,
        // Its join link (docs/features/online-competitions/join-link.md) - null = off
        public null|string $onlineJoinToken = null,
        // People who came through it (CountOnlineJoiners' rule)
        public int $onlineJoiners = 0,
        // A round of it uses online timing (GetRoundsWithOnlineTiming) - it has a control room and a join link
        public bool $usesOnlineTiming = false,
        // On the list without a profile (ParticipantsSheetState::linkCounts()) - claim slips are printed for them
        public int $notLinked = 0,
    ) {
    }
}
