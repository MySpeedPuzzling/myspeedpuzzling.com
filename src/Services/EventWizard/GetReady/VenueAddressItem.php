<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard\GetReady;

use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRow;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * "Online venue - share the check-in address" (docs/features/online-competitions/venue.md §3): an event with online
 * timing whose organisation has a venue. The address with Copy, when people can check in, and - for the organisation's
 * team only - the passcode and the way to the venue's page. Done once the venue is open. Also on the wizard's "All set".
 */
readonly final class VenueAddressItem implements GetReadyItem
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function order(): int
    {
        return 44;
    }

    public function row(GetReadyFacts $facts): null|GetReadyRow
    {
        $venue = $facts->venue;

        if ($venue === null || $facts->isOnline === false || $facts->firstOnlineRound() === null) {
            return null;
        }

        // The event's own helpers open its pages too - the passcode is for every event of the organisation
        $isTeam = $this->security->isGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $venue->organizationId);

        return new GetReadyRow(
            key: 'venue_address',
            labelKey: 'event_wizard.get_ready.venue',
            done: $venue->isOpen,
            route: $isTeam ? 'online_venue_settings' : null,
            routeParameters: ['organizationId' => $venue->organizationId],
            linkKey: $venue->isOpen ? 'event_wizard.get_ready.link.manage' : 'online_venue.settings.open_now',
            noteKey: match (true) {
                // The venue lists only what everybody may see (GetVenueEvents): approved first, then published
                $venue->isEventApproved === false => 'event_wizard.get_ready.venue_unapproved',
                $venue->isOpen === false => 'event_wizard.get_ready.venue_closed',
                $venue->isEventDraft => 'event_wizard.get_ready.venue_open_draft',
                default => 'event_wizard.get_ready.venue_open',
            },
            noteParameters: ['%hours%' => GetVenueEvents::OPENS_BEFORE_HOURS],
            copyRoute: 'online_venue_page',
            copyRouteParameters: ['slug' => $venue->slug],
            passcode: $isTeam ? $venue->passcode : null,
        );
    }
}
