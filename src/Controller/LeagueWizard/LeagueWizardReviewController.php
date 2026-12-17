<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use SpeedPuzzling\Web\FormData\LeagueWizardPuzzleGroupFormData;
use SpeedPuzzling\Web\Message\PublishCompetition;
use SpeedPuzzling\Web\Message\PublishCompetitionSeries;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Message\PublishLeagueWizard;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\EventWizard\WizardAnswers;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The league wizard's review (creation-wizard.md "A league"): every answer with a link back to its step, what is still
 * open (puzzles, teams), how make-up nights and the awards night work (J17), then Publish - the draft home series, the
 * draft events of the league's nights and the league in one transaction (PublishLeagueWizard; a new event of a
 * non-trusted organiser goes to the admins' approval as on the event wizard) - or "Keep as draft" (the league's page).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardReviewController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueWizardPages $pages,
        private readonly LeagueRulesResolver $leagueRulesResolver,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly WizardAnswers $wizardAnswers,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}/shrnuti',
            'en' => '/en/league-wizard/{leagueId}/review',
            'es' => '/es/league-wizard/{leagueId}/review',
            'ja' => '/ja/league-wizard/{leagueId}/review',
            'fr' => '/fr/league-wizard/{leagueId}/review',
            'de' => '/de/league-wizard/{leagueId}/review',
        ],
        name: 'league_wizard_review',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $state = $this->pages->state($leagueId);

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-wizard-publish-' . $state->leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            if ($state->hasNights() === false) {
                return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            }

            // Published already (another tab): nothing to send again
            if ($state->published === false) {
                $this->messageBus->dispatch($this->publish($state));
                $this->leagueLiveUpdates->changed($state->leagueId);
            }

            return $this->redirectToRoute('league_wizard_done', ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
        }

        $resolved = $this->leagueRulesResolver->resolve($state->rules);

        return LeagueWizardPages::private($this->render('league_wizard/review.html.twig', [
            'state' => $state,
            'step' => LeagueWizardStep::Review,
            // "A pool to pick from" chosen while no night has a puzzle (LeagueWizardPuzzlesController)
            'pool_waiting' => $state->nightsWithPuzzles() === 0 && array_any(
                [null, ...array_column($state->divisions, 'id')],
                fn (null|string $divisionId): bool => $this->wizardAnswers->of($state->leagueId, LeagueWizardPuzzlesController::poolQuestion($divisionId)) === LeagueWizardPuzzleGroupFormData::POOL,
            ),
            'rules_lines' => [
                $resolved->scoring->rule->explain($resolved->scoring->params),
                $resolved->count->rule->explain($resolved->count->params),
                $resolved->missedWeek->rule->explain($resolved->missedWeek->params),
            ],
        ]));
    }

    private function publish(LeagueWizardState $state): PublishLeagueWizard
    {
        $notifyAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false;
        $events = [];

        // Only the events this player may change (LeagueWizardPages::state()) - the others are their organisers' to
        // publish; an edition is never put in front of the admins by itself (PublishCompetitionHandler)
        foreach ($state->events() as $competitionId => $event) {
            if ($event['draft'] && $event['editable']) {
                $events[] = new PublishCompetition($competitionId, notifyAdmin: $notifyAdmin);
            }
        }

        return new PublishLeagueWizard(
            league: new PublishLeague($state->leagueId),
            events: $events,
            series: $state->seriesId !== null && $state->homeDraft ? new PublishCompetitionSeries($state->seriesId, notifyAdmin: $notifyAdmin) : null,
        );
    }
}
