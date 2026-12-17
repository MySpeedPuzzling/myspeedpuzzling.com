<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Query\GetEventDeletionFacts;
use SpeedPuzzling\Web\Query\GetEventWizardSeries;
use SpeedPuzzling\Web\Query\GetMovableEvents;
use SpeedPuzzling\Web\Results\EventWizardSeriesRound;
use SpeedPuzzling\Web\Results\SeriesEdition;
use SpeedPuzzling\Web\Security\CompetitionSeriesEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageCompetitionSeriesController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionSeries $getCompetitionSeries,
        private readonly GetEventWizardSeries $getEventWizardSeries,
        private readonly GetMovableEvents $getMovableEvents,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetEventDeletionFacts $getEventDeletionFacts,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-serie/{seriesId}',
            'en' => '/en/manage-series/{seriesId}',
            'es' => '/es/manage-series/{seriesId}',
            'ja' => '/ja/manage-series/{seriesId}',
            'fr' => '/fr/manage-series/{seriesId}',
            'de' => '/de/manage-series/{seriesId}',
        ],
        name: 'manage_competition_series',
    )]
    public function __invoke(string $seriesId): Response
    {
        $this->denyAccessUnlessGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $seriesId);

        $series = $this->getCompetitionSeries->byId($seriesId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $upcomingEditions = $this->getCompetitionSeries->upcomingEditions($seriesId);
        $pastEditions = $this->getCompetitionSeries->pastEditions($seriesId);

        $competitionIds = array_map(static fn (SeriesEdition $edition): string => $edition->competitionId, [...$upcomingEditions, ...$pastEditions]);

        // Each date's rounds - "Rounds & times": a round's time or who competes is one tap from here (its edit form,
        // back to this page)
        /** @var array<string, list<EventWizardSeriesRound>> $editionRounds */
        $editionRounds = [];
        foreach ($this->getEventWizardSeries->editions($seriesId) as $edition) {
            $editionRounds[$edition->competitionId] = $edition->rounds;
        }

        return $this->render('manage_competition_series.html.twig', [
            'series' => $series,
            'upcoming_editions' => $upcomingEditions,
            'past_editions' => $pastEditions,
            'edition_rounds' => $editionRounds,
            // What Delete in a date's ⋯ menu names
            'deletions' => $this->getEventDeletionFacts->ofEvents(array_values($competitionIds)),
            // "Add existing events" - only for an organiser who has one-time events
            'has_events_to_add' => $profile !== null && $series->rejectedAt === null && $this->getMovableEvents->hasAny($profile->playerId),
        ]);
    }
}
