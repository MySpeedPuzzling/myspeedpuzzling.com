<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LiveEventDays;

/**
 * An event "Your event is live" may point the player to around now (GetLiveEventCandidates) - cached for minutes by
 * LiveEventShortcuts, so it holds no "today": LiveEventDays decides that on every page view. The ids, tokens and slugs
 * after the name only recognise the event's own pages (LiveEventShortcuts::isOnItsPage()).
 */
readonly final class LiveEventCandidate
{
    /**
     * @param list<string> $roundIds lower-case, every round of the event
     */
    public function __construct(
        public string $competitionId,
        public CompetitionReference $reference,
        public bool $isOnline,
        public bool $isOrganiser,
        // the player's personal competition page (GetEventAttendance's rule), null without one
        public null|string $competeToken,
        public null|string $joinToken,
        public null|string $venueSlug,
        public array $roundIds,
        public LiveEventDays $days,
    ) {
    }
}
