<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where "Your event is live" leads (docs/features/live-event-shortcut.md "Where it leads") - organising wins over taking
 * part.
 */
enum LiveEventShortcutRole: string
{
    // An online event's organiser: its Online timing page
    case OnlineOrganiser = 'online_organiser';
    // Any other organiser: the event's Overview (manage_competition) - the round to work on now
    case Organiser = 'organiser';
    // A participant with a personal link of an online round: their competition page
    case Competitor = 'competitor';
    // Anybody else taking part: the public event page
    case Attendee = 'attendee';

    /**
     * The short word after the event's name - only where the destination is not the event page itself
     */
    public function wordKey(): null|string
    {
        return match ($this) {
            self::OnlineOrganiser => 'online_rounds.links.title',
            self::Organiser => 'live_event_pill.role.manage',
            self::Competitor => 'live_event_pill.role.compete',
            self::Attendee => null,
        };
    }
}
