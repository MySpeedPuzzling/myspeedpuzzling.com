<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OfficialResults;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The organiser's control room during the event (docs/features/competitions-management/results-desk.md): every
 * round with how far its results are, whether they are public and the one thing to do there by phase (LeagueNightsNow -
 * the same rule as Overview and Rounds), every other tool in its menu, and "Advance the qualified" across rounds. The counters follow the rounds'
 * private Mercure topics (one subscription for all of them, renewed through `official_results_competition_state`).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CompetitionResultsOverviewController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly EventRounds $eventRounds,
        private readonly OfficialResultsSubscription $subscription,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/prehled-vysledku-udalosti/{competitionId}',
            'en' => '/en/manage-event-results/{competitionId}',
            'es' => '/es/manage-event-results/{competitionId}',
            'ja' => '/ja/manage-event-results/{competitionId}',
            'fr' => '/fr/manage-event-results/{competitionId}',
            'de' => '/de/manage-event-results/{competitionId}',
        ],
        name: 'competition_results_overview',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
    )]
    public function __invoke(string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $rounds = $this->eventRounds->of($competition->id, withPublicPages: true);

        $response = $this->render('official_results/competition_results_overview.html.twig', [
            'competition' => $competition,
            'rounds' => $rounds,
            'now' => LeagueNightsNow::of($rounds),
            'mercure' => $this->subscription->forRounds(array_map(static fn ($round): string => $round->round->id, $rounds)),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
