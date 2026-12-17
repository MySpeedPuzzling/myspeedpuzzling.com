<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Message\PublishCompetition;
use SpeedPuzzling\Web\Message\PublishEventIntoSeries;
use SpeedPuzzling\Web\Query\GetCompetitionAdvancementSteps;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Query\GetManagedSeries;
use SpeedPuzzling\Web\Query\GetRoundPuzzlesForManagement;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\EventWizardProgress;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionToolkitVoter;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardExtras;
use SpeedPuzzling\Web\Services\Restructuring\MoveRefusalText;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardPath;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\EventGetReadyChecklist;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * The event creation wizard's "Review" (W-creation-wizard-research.md §3.9): every value of the draft, the inferred ones
 * included (the round's name, zone, time limit, the secret puzzle's reveal), each with an "edit" link back to its step;
 * whether it is public at once (under an approved organization - OrganizationApprovalPolicy approved it on creation)
 * or after an admin's check (several rounds, W5: every round's start, who competes, puzzles with their secret and reveal,
 * and the toolkit's advancement steps and standings); then **Publish** (PublishCompetition - the admins' e-mail on the first publish, never for
 * an admin) → the event's edit page (with "Part of one of your series?" answered, the draft becomes a date of that series
 * first - PublishEventIntoSeries), or **Keep as draft** → the draft's page, as the classic form does.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardReviewController extends AbstractController
{
    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetRoundPuzzlesForManagement $getRoundPuzzlesForManagement,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly EventWizardDefaults $defaults,
        private readonly EventWizardExtras $extras,
        private readonly GetCompetitionAdvancementSteps $getCompetitionAdvancementSteps,
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly GetManagedSeries $getManagedSeries,
        private readonly MoveRefusalText $moveRefusalText,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/{competitionId}/review',
        name: 'event_wizard_review',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $player = $this->access->player();
        $progress = $this->access->draft($competitionId, EventWizardStep::Review);

        if ($progress === null) {
            return $this->redirectToRoute('manage_competition', ['competitionId' => $competitionId]);
        }

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('event_wizard_review_' . $competitionId, $request->request->getString('_token')) === false) {
                return $this->page($progress, $competitionId, $player->playerId, $this->translator->trans('event_wizard.review.invalid'));
            }

            $seriesId = $request->request->getString('series');

            if ($seriesId !== '') {
                return $this->intoSeries($progress, $competitionId, $player->playerId, $seriesId, $request->request->getString('action') === 'publish');
            }

            if ($request->request->getString('action') === 'publish') {
                // An admin's own publish puts nothing in front of the admins
                $this->messageBus->dispatch(new PublishCompetition($competitionId, notifyAdmin: $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false));

                $competition = $this->competitionRepository->get($competitionId);
                $approved = $competition->isApproved() && $competition->isRejected() === false;
                $this->addFlash('success', $this->translator->trans($approved ? 'drafts_core.flash.published' : 'drafts_core.flash.published_waiting'));
                // The edit page opens its "Get ready" checklist with "Published - here's what's left" (W2)
                $this->addFlash(EventGetReadyChecklist::PUBLISHED_FLASH, '1');

                return $this->redirectToRoute('manage_competition', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }

            $this->addFlash('success', $this->translator->trans('organizer_tools.flash.saved_as_draft'));

            return $this->redirect($this->competitionDetailUrl->of($competitionId), Response::HTTP_SEE_OTHER);
        }

        return $this->page($progress, $competitionId, $player->playerId);
    }

    /**
     * "Part of one of your series?": the draft becomes a date of the series - published with it, or kept as a draft there
     */
    private function intoSeries(EventWizardProgress $progress, string $competitionId, string $playerId, string $seriesId, bool $publish): Response
    {
        $offered = array_map(static fn (ManagedSeries $series): string => $series->id, $this->getManagedSeries->forPlayer($playerId));

        // Left the series' team since the page was opened, or the series is gone
        if (in_array($seriesId, $offered, true) === false) {
            return $this->page($progress, $competitionId, $playerId, $this->translator->trans('event_wizard.review.series_gone'));
        }

        try {
            $this->messageBus->dispatch($publish
                ? new PublishEventIntoSeries($competitionId, $seriesId, $playerId)
                : new MoveEventToSeries($competitionId, $seriesId, $playerId, numberTakenSlug: true));
        } catch (Throwable $failure) {
            $refusal = $this->moveRefusalText->of($failure) ?? throw $failure;

            return $this->page($progress, $competitionId, $playerId, $refusal, $seriesId);
        }

        if ($publish === false) {
            $this->addFlash('success', $this->translator->trans('organizer_tools.flash.saved_as_draft'));

            return $this->redirect($this->competitionDetailUrl->of($competitionId), Response::HTTP_SEE_OTHER);
        }

        $isPublic = $this->competitionRepository->get($competitionId)->isPubliclyVisible();
        $this->addFlash('success', $this->translator->trans($isPublic ? 'drafts_core.flash.published' : 'event_wizard.review.flash_series_not_public'));
        $this->addFlash(EventGetReadyChecklist::PUBLISHED_FLASH, '1');

        return $this->redirectToRoute('manage_competition', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
    }

    private function page(EventWizardProgress $progress, string $competitionId, string $playerId, null|string $error = null, null|string $chosenSeriesId = null): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $roundId = $progress->state?->singleRoundId;
        $round = $roundId !== null ? $this->competitionRoundRepository->get($roundId) : null;

        // Several rounds (W5): every round with its start, who competes, puzzles (secret + reveal) and the toolkit's
        // advancement steps and standings the Structure step set up (never published by the wizard)
        $severalRounds = $progress->path === EventWizardPath::SeveralRounds;
        $rounds = $severalRounds ? $this->competitionRoundRepository->ofCompetition($competition) : [];
        $roundsPuzzles = [];
        foreach ($rounds as $severalRound) {
            $roundsPuzzles[$severalRound->id->toString()] = $this->getRoundPuzzlesForManagement->ofRound($severalRound->id->toString());
        }
        $toolkit = $severalRounds && $this->isGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $competitionId);

        return $this->render('event_wizard/review.html.twig', [
            'progress' => $progress,
            'step' => EventWizardStep::Review,
            'competition' => $this->getCompetitionEvents->byId($competitionId),
            'round' => $round,
            'round_name_generated' => $round !== null && $round->name === $this->defaults->roundName($round->category),
            'round_puzzles' => $round !== null ? $this->getRoundPuzzlesForManagement->ofRound($round->id->toString()) : [],
            // What the Extras step switched on (W6) - listed with "edit" back to it
            'extras' => $progress->has(EventWizardStep::Extras)
                ? $this->extras->of($competitionId, $this->isGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $competitionId))
                : null,
            'rounds' => $rounds,
            'rounds_puzzles' => $roundsPuzzles,
            'advancement_steps' => $toolkit ? $this->getCompetitionAdvancementSteps->ofCompetition($competitionId) : [],
            'standings' => $toolkit ? $this->getCompetitionStandings->ofCompetition($competitionId) : [],
            'approved_at_once' => $competition->isApproved() && $competition->isRejected() === false,
            'managed_series' => $this->getManagedSeries->forPlayer($playerId),
            'chosen_series_id' => $chosenSeriesId,
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
