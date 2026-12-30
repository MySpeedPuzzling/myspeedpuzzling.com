<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventsPage;

use SpeedPuzzling\Web\Results\EventOccurrence;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The links of the events page: an occurrence's page (CompetitionReference routing), a series page, an archive year.
 * Paths, not absolute URLs. Null when the route's slugs are missing - the item is listed without a link.
 */
readonly final class EventUrls
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * A session of several (rounds on separate days) links to its first round on the event page: `#round-<id>`.
     */
    public function occurrence(EventOccurrence $occurrence): null|string
    {
        $url = $this->occurrencePage($occurrence);

        if ($url === null || $occurrence->session === null) {
            return $url;
        }

        return $url . '#round-' . $occurrence->session->firstRoundId;
    }

    /**
     * The event's (or edition's) page itself - the same for every session (ItemList JSON-LD).
     */
    public function occurrencePage(EventOccurrence $occurrence): null|string
    {
        $reference = $occurrence->reference();
        $route = $reference->routeName();

        if ($route === null) {
            return null;
        }

        return $this->urlGenerator->generate($route, $reference->routeParameters());
    }

    /**
     * The occurrence's partner finder page (docs/features/partner-finder.md) - the rule of PartnerFinderUrls::forSlugs():
     * an edition under its series, a one-time event under its own slug, nothing without a slug
     */
    public function partnerFinder(EventOccurrence $occurrence): null|string
    {
        $reference = $occurrence->reference();

        if ($reference->slug === null || $reference->isSeries) {
            return null;
        }

        return $reference->seriesSlug !== null
            ? $this->urlGenerator->generate('edition_partners', ['seriesSlug' => $reference->seriesSlug, 'editionSlug' => $reference->slug])
            : $this->urlGenerator->generate('event_partners', ['slug' => $reference->slug]);
    }

    /** "Your registration" of the viewer (MyRegistrationController) */
    public function myRegistration(string $competitionId): string
    {
        return $this->urlGenerator->generate('my_registration', ['competitionId' => $competitionId]);
    }

    public function series(null|string $slug): null|string
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        return $this->urlGenerator->generate('competition_series_detail', ['slug' => $slug]);
    }

    public function organization(string $slug): string
    {
        return $this->urlGenerator->generate('organization_detail', ['slug' => $slug]);
    }

    public function archive(int $year): string
    {
        return $this->urlGenerator->generate('events_archive', ['year' => $year]);
    }
}
