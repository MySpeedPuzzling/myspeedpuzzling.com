<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How public pages show the names an organiser typed for their participants -
 * `competition.participant_names` (docs/features/competitions-management/participant-names-privacy.md). NULL stored =
 * full names, as always. Organiser surfaces (sheet, desk, judges, exports, name tags) show full names whatever it says.
 */
enum ParticipantNamesShown: string
{
    // "Jan M." from midnight after the event's last day, in its zone - full names while it is prepared and runs
    case ShortenedAfterEvent = 'after_event';

    // "Jan M." on every public surface, from the start
    case Shortened = 'always';
}
