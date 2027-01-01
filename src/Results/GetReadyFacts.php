<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\QrTagMode;

/**
 * Everything the "Get ready" checklist derives its rows from (GetEventGetReadyFacts, a fixed number of statements) -
 * data only, nothing stored for the checklist. A new checklist item (W6) that needs a fact adds it here and to the query.
 */
readonly final class GetReadyFacts
{
    /**
     * @param list<GetReadyRoundFacts> $rounds by start, then name
     */
    public function __construct(
        public string $competitionId,
        public bool $isDraft,
        public bool $isOnline,
        public null|DateTimeImmutable $dateFrom,
        public null|DateTimeImmutable $dateTo,
        public bool $registrationManaged,
        public null|int $capacity,
        // Participants holding a spot (CompetitionParticipantGoing)
        public int $participantsGoing,
        public int $refereesCount,
        // Timer screens (DisplayKind::Screen) - an OBS overlay is not for the hall's TV
        public int $screenDisplaysCount,
        public array $rounds,
        // Whom the competition toolkit's tips are for (COMPETITION_TOOLKIT_MANAGE)
        public bool $toolkitAvailable,
        public DateTimeImmutable $now,
        // Stream overlays (DisplayKind::Overlay) - the Extras step's "Overlay for a live stream" (W6)
        public int $overlayDisplaysCount = 0,
        // The chosen QR tag mode (competitor pages & QR) - null = name tags as before
        public null|QrTagMode $qrTagMode = null,
        // People on the list (not removed) without a MySpeedPuzzling profile linked (participant-linking.md §7.5)
        public int $participantsNotLinked = 0,
        // A calendar event ("Something else" - kinds without Competition, no round): no round or judge rows
        public bool $calendarEvent = false,
        // The event's join link (docs/features/online-competitions/join-link.md §3.4) - null = off
        public null|string $onlineJoinToken = null,
        // The organisation's online venue (its own or the series' - docs/features/online-competitions/venue.md §3)
        public null|GetReadyVenueFacts $venue = null,
        // Places of whole pairs and teams nobody has a name for yet (TeamPlaces) - taken all the same
        public int $freeTeamPlaces = 0,
    ) {
    }

    /**
     * The first round using online timing (by start) - null when none does
     */
    public function firstOnlineRound(): null|GetReadyRoundFacts
    {
        foreach ($this->rounds as $round) {
            if ($round->usesOnlineTiming) {
                return $round;
            }
        }

        return null;
    }

    /**
     * A round has a puzzle hidden until it starts (a test run must then reveal nothing: "Reveal" unticked in person,
     * "Test start" with online timing)
     */
    public function hasSecretPuzzles(): bool
    {
        foreach ($this->rounds as $round) {
            if ($round->secretPuzzlesCount > 0) {
                return true;
            }
        }

        return false;
    }

    public function hasEntries(): bool
    {
        foreach ($this->rounds as $round) {
            if ($round->entriesTotal > 0) {
                return true;
            }
        }

        return false;
    }
}
