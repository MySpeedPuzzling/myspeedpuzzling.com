<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where somebody registered reaches the organisers (docs/features/competitions-management/registration.md "Own questions"): the
 * page of the organisation, an edition's is its series', else the event's or the series' own address, else the event's page here -
 * never nothing: after the last day for changes it is the only way left.
 */
readonly final class OrganisersContactUrl
{
    public function __construct(
        private GetCompetitionSeries $getCompetitionSeries,
        private CompetitionDetailUrl $competitionDetailUrl,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function of(CompetitionEvent $competition): string
    {
        return $this->known($competition) ?? $this->competitionDetailUrl->of($competition->id);
    }

    /** Null = the organisers left no address, only the event's page here */
    public function known(CompetitionEvent $competition): null|string
    {
        $series = $competition->seriesId !== null ? $this->getCompetitionSeries->byId($competition->seriesId) : null;
        $organization = $competition->organization ?? $series?->organization;

        if ($organization !== null && $organization->isPublic) {
            return $this->urlGenerator->generate('organization_detail', ['slug' => $organization->slug]);
        }

        return $competition->link ?? $series?->link;
    }
}
