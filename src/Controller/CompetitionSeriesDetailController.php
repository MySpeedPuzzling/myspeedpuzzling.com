<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Query\GetCompetitionPageSections;
use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Query\GetEventGoingCounts;
use SpeedPuzzling\Web\Query\GetEventOccurrences;
use SpeedPuzzling\Web\Query\GetEventsViewerData;
use SpeedPuzzling\Web\Results\DraftState;
use SpeedPuzzling\Web\Results\EventOccurrence;
use SpeedPuzzling\Web\Results\EventsPage\ManageRef;
use SpeedPuzzling\Web\Security\CompetitionSeriesEditVoter;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionOnPage;
use SpeedPuzzling\Web\Services\EventDetail\SeriesPageBuilder;
use SpeedPuzzling\Web\Services\EventDetail\SeriesPodiumResolver;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The series page (docs/features/events-page/detail-pages.md "Series page"): the series, its occurrences in one
 * statement, the going counts of the coming ones, and for a signed-in visitor their going/follow rows - SeriesPageBuilder
 * turns them into the page. An unapproved or rejected series is reachable at its URL (noindex, no star); a draft one
 * only for its team and admins (404 for everybody else, the draft banner for them).
 */
final class CompetitionSeriesDetailController extends AbstractController
{
    public function __construct(
        readonly private GetCompetitionSeries $getCompetitionSeries,
        readonly private GetCompetitionPageSections $getCompetitionPageSections,
        readonly private GetEventOccurrences $getEventOccurrences,
        readonly private GetEventGoingCounts $getEventGoingCounts,
        readonly private GetEventsViewerData $getEventsViewerData,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SeriesPageBuilder $seriesPageBuilder,
        readonly private ClockInterface $clock,
        readonly private SeriesPodiumResolver $seriesPodiumResolver,
        readonly private EventCollectionOnPage $eventCollectionOnPage,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/serie/{slug}',
            'en' => '/en/series/{slug}',
            'es' => '/es/series/{slug}',
            'ja' => '/ja/series/{slug}',
            'fr' => '/fr/series/{slug}',
            'de' => '/de/series/{slug}',
        ],
        name: 'competition_series_detail',
    )]
    public function __invoke(string $slug, Request $request): Response
    {
        $series = $this->getCompetitionSeries->bySlug($slug);

        // A draft series (and so every edition of it) exists only for its team and admins
        // (docs/features/organizations/README.md "Drafts", P5) - the voter is asked only for a draft
        if ($series->isDraft && $this->isGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $series->id) === false) {
            throw new DraftNotVisible();
        }

        $now = $this->clock->now();

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $viewer = $profile !== null ? $this->getEventsViewerData->forPlayer($profile->playerId) : null;
        // Its team (and admins) see its draft editions too, tagged (docs/features/organizations/README.md, P6)
        $canManage = $viewer !== null && (
            $this->isGranted('ADMIN_ACCESS')
            || $this->isGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $series->id)
        );
        $occurrences = $this->getEventOccurrences->forSeries($series->id, includeDrafts: $canManage);

        // "N going" + "N looking for a partner" of the coming editions, one statement
        $counts = $this->getEventGoingCounts->forCompetitions(SeriesPageBuilder::comingCompetitionIds($occurrences, $now));

        $page = $this->seriesPageBuilder->build(
            series: $series,
            occurrences: $occurrences,
            goingCounts: $counts->going,
            viewer: $viewer,
            now: $now,
            locale: $request->getLocale(),
            partnerListingCounts: $counts->partnerListings,
        );

        return $this->render('competition_series_detail.html.twig', [
            'series' => $series,
            'page' => $page,
            // Organiser-written sections: queried only when one shows, and only on a public series - nothing an organiser
            // writes is published before the series is approved and published
            'page_sections' => $series->hasPageSections && $series->isPubliclyVisible()
                ? $this->getCompetitionPageSections->forSeriesPage($series->id)
                : [],
            // "Puzzles people bring": no statement on a series without a collection, two on one with it
            'event_collection' => $this->eventCollectionOnPage->ofSeries($series, $profile?->playerId),
            'series_publicly_visible' => $series->isPubliclyVisible(),
            // The latest finished edition's top 3 on top (detail-pages.md "Results on the event page") - nothing is read
            // while no past edition has results
            'podium' => $series->slug !== null
                ? $this->seriesPodiumResolver->resolve($series->slug, $series->isPubliclyVisible(), $occurrences, $now)
                : null,
            // The byline (docs/features/organizations/README.md): "Organized by", "Who can enter", "When it happens"
            'organization' => $series->organization,
            'eligibility' => $series->eligibility,
            'event_types' => EventTypes::shownOf($series->eventTypes),
            'schedule' => $series->schedule,
            'draft_state' => $series->isDraft
                ? new DraftState(DraftState::KIND_SERIES, $series->id, $series->name, true)
                : null,
            'manage' => new ManageRef(ManageRef::KIND_SERIES, $series->id, $series->name),
            // The ⋯ menu's host: only for viewers with a ⋯ on the page - the series' organisers and admins, or an
            // organiser of one of its editions (their row ⋯)
            'show_menu' => $viewer !== null && (
                $canManage
                || array_intersect(
                    array_map(static fn (EventOccurrence $occurrence): string => strtolower($occurrence->competitionId), $occurrences),
                    $viewer->organizedCompetitionIds(),
                ) !== []
            ),
            'today' => OccurrenceDates::today($now),
        ]);
    }
}
