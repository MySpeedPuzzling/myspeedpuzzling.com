<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The status an organiser sees on "Manage events" (docs/features/events-page/README.md). Rejected wins over everything,
 * then a draft (docs/features/organizations/README.md), then waiting for approval.
 */
enum OrganizerBadge: string
{
    case Draft = 'draft';
    case WaitingForApproval = 'waiting_for_approval';
    case Rejected = 'rejected';
    case Live = 'live';
    case Upcoming = 'upcoming';
    /** Between its days: a night is over, the next one is to come (a league of Tuesdays) - its text says when, `%date%` */
    case UnderWay = 'under_way';
    case Past = 'past';
    case DateNotSet = 'date_not_set';

    public function translationKey(): string
    {
        return 'events_organizer.badge.' . $this->value;
    }
}
