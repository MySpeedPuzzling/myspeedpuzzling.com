<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetCompetitionSlugsForSitemap;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SitemapEventsController extends AbstractController
{
    use SitemapResponseTrait;

    public function __construct(
        readonly private GetCompetitionSlugsForSitemap $getCompetitionSlugsForSitemap,
    ) {
    }

    #[Route(path: '/sitemap-events.xml', name: 'sitemap_events')]
    public function __invoke(): Response
    {
        $entries = [];

        foreach ($this->getCompetitionSlugsForSitemap->standaloneEventSlugs() as $slug) {
            array_push($entries, ...$this->localizedEntries('event_detail', [
                'slug' => $slug,
            ]));
        }

        foreach ($this->getCompetitionSlugsForSitemap->seriesSlugs() as $slug) {
            array_push($entries, ...$this->localizedEntries('competition_series_detail', [
                'slug' => $slug,
            ]));
        }

        // Publicly visible organizations (docs/features/organizations/README.md "Organization page") - never a draft
        foreach ($this->getCompetitionSlugsForSitemap->organizationSlugs() as $slug) {
            array_push($entries, ...$this->localizedEntries('organization_detail', [
                'slug' => $slug,
            ]));
        }

        foreach ($this->getCompetitionSlugsForSitemap->editionSlugPairs() as $edition) {
            array_push($entries, ...$this->localizedEntries('edition_detail', [
                'seriesSlug' => $edition['series_slug'],
                'editionSlug' => $edition['edition_slug'],
            ]));
        }

        foreach ($this->getCompetitionSlugsForSitemap->roundResultSlugs() as $round) {
            if ($round['series_slug'] === null) {
                array_push($entries, ...$this->localizedEntries('event_round_results', [
                    'slug' => $round['event_slug'],
                    'roundSlug' => $round['round_slug'],
                ]));

                continue;
            }

            array_push($entries, ...$this->localizedEntries('edition_round_results', [
                'seriesSlug' => $round['series_slug'],
                'editionSlug' => $round['event_slug'],
                'roundSlug' => $round['round_slug'],
            ]));
        }

        // Published standings (competition toolkit A7)
        foreach ($this->getCompetitionSlugsForSitemap->standingSlugs() as $standing) {
            if ($standing['series_slug'] === null) {
                array_push($entries, ...$this->localizedEntries('event_standing', [
                    'slug' => $standing['event_slug'],
                    'standingSlug' => $standing['standing_slug'],
                ]));

                continue;
            }

            array_push($entries, ...$this->localizedEntries('edition_standing', [
                'seriesSlug' => $standing['series_slug'],
                'editionSlug' => $standing['event_slug'],
                'standingSlug' => $standing['standing_slug'],
            ]));
        }

        // Brackets with a published round (competition toolkit A9)
        foreach ($this->getCompetitionSlugsForSitemap->bracketSlugs() as $bracket) {
            if ($bracket['series_slug'] === null) {
                array_push($entries, ...$this->localizedEntries('event_bracket', ['slug' => $bracket['event_slug']]));

                continue;
            }

            array_push($entries, ...$this->localizedEntries('edition_bracket', [
                'seriesSlug' => $bracket['series_slug'],
                'editionSlug' => $bracket['event_slug'],
            ]));
        }

        // Public leagues with a week that counts (leagues PUB)
        foreach ($this->getCompetitionSlugsForSitemap->leagueSlugs() as $slug) {
            array_push($entries, ...$this->localizedEntries('league_detail', ['slug' => $slug]));
        }

        // One page per year of past events (docs/features/events-page/README.md, "SEO")
        foreach ($this->getCompetitionSlugsForSitemap->archiveYears() as $year) {
            array_push($entries, ...$this->localizedEntries('events_archive', [
                'year' => $year,
            ]));
        }

        return $this->urlsetResponse($entries);
    }
}
