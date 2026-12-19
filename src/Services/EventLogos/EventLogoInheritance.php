<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventLogos;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Results\InheritedLogo;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\EventLogoSource;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The logo an event or a series would show without one of its own, for its edit forms (EventLogo: its series', else its
 * organization's). An organization lends it on the form like in the crumbs: while it is publicly visible, or to its
 * team - an event's editor who is not on a draft organization's team never learns its name or logo here.
 */
readonly final class EventLogoInheritance
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function ofCompetition(Competition $competition): null|InheritedLogo
    {
        $organization = $competition->organization ?? $competition->series?->organization;

        return $this->inherited(
            EventLogo::of(null, $competition->series?->logo, $this->shownLogo($organization)),
            $competition->series,
            $organization,
        );
    }

    public function ofSeries(CompetitionSeries $series): null|InheritedLogo
    {
        return $this->inherited(EventLogo::ofSeries(null, $this->shownLogo($series->organization)), $series, $series->organization);
    }

    /**
     * A new event or series about to be created in this organization (the wizards' Basics)
     */
    public function ofOrganization(null|Organization $organization): null|InheritedLogo
    {
        return $this->inherited(EventLogo::of(null, null, $this->shownLogo($organization)), null, $organization);
    }

    private function inherited(null|EventLogo $logo, null|CompetitionSeries $series, null|Organization $organization): null|InheritedLogo
    {
        if ($logo === null) {
            return null;
        }

        $name = $logo->source === EventLogoSource::Series ? $series?->name : $organization?->name;

        return $name !== null ? new InheritedLogo($logo, $name) : null;
    }

    private function shownLogo(null|Organization $organization): null|string
    {
        if ($organization === null) {
            return null;
        }

        if ($organization->isPubliclyVisible() || $this->authorizationChecker->isGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $organization->id->toString())) {
            return $organization->logo;
        }

        return null;
    }
}
