<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventSetupFacts;
use SpeedPuzzling\Web\Query\GetTeamWishes;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardResume;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\EventGetReadyChecklist;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEventHostCards;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An event's home for its organiser, the "Overview" tab (docs/features/organizer-pages.md "An event"): the round to work
 * on now, what is left to get ready (EventGetReadyChecklist, none once the event is over) and what is set up.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageCompetitionController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly EventRounds $eventRounds,
        private readonly GetEventSetupFacts $getEventSetupFacts,
        private readonly EventGetReadyChecklist $getReadyChecklist,
        private readonly EventWizardResume $eventWizardResume,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineEventHostCards $onlineEventHostCards,
        private readonly GetTeamWishes $getTeamWishes,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-udalosti/{competitionId}',
            'en' => '/en/manage-event/{competitionId}',
            'es' => '/es/manage-event/{competitionId}',
            'ja' => '/ja/manage-event/{competitionId}',
            'fr' => '/fr/manage-event/{competitionId}',
            'de' => '/de/manage-event/{competitionId}',
        ],
        name: 'manage_competition',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $rounds = $this->eventRounds->of($competitionId);

        $getReady = $this->getReadyChecklist->of($competitionId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
        $wizardContinue = $getReady !== null && $this->eventWizardResume->offered($competition->isDraft, $competition->seriesId !== null, $getReady->roundsCount);
        // Just published from the wizard's Review (EventWizardReviewController): the checklist open, "here's what's left"
        $session = $getReady !== null ? $request->getSession() : null;
        $justPublished = $session instanceof FlashBagAwareSessionInterface && $session->getFlashBag()->get(EventGetReadyChecklist::PUBLISHED_FLASH) !== [];

        $now = LeagueNightsNow::of($rounds);
        $setup = $this->getEventSetupFacts->of($competitionId);
        $hostCards = $this->onlineEventHostCards->of($competition, $rounds, $now, $setup, over: $getReady === null, wizardGoesOn: $wizardContinue);

        return $this->render('event_manage/overview.html.twig', [
            'competition' => $competition,
            'rounds' => $rounds,
            'now' => $now,
            'setup' => $setup,
            'host_cards' => $hostCards,
            'get_ready' => $getReady,
            'get_ready_published' => $justPublished,
            'wizard_continue' => $wizardContinue,
            'teammates_to_answer' => $competition->registrationHasOwnQuestions ? $this->getTeamWishes->waitingAt($competitionId) : [],
        ]);
    }
}
