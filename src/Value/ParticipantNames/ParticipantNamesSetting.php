<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;

/**
 * An event's choice of how public pages show its participants' names, and the one rule of when they are shortened
 * (docs/features/competitions-management/participant-names-privacy.md "When"): "always" = from the start, "after the
 * event" = from the end of its last day in its zone (Competition::endsAt()) - never for an event without a date.
 */
readonly final class ParticipantNamesSetting
{
    public function __construct(
        public null|ParticipantNamesShown $shown,
        public ParticipantNameOrder $order,
        // The end of the event's last day (Competition::endsAt()), null for an event without a date
        public null|DateTimeImmutable $endsAt,
    ) {
    }

    public function shortensAt(DateTimeImmutable $now): bool
    {
        return match ($this->shown) {
            null => false,
            ParticipantNamesShown::Shortened => true,
            ParticipantNamesShown::ShortenedAfterEvent => $this->endsAt !== null && $now >= $this->endsAt,
        };
    }
}
