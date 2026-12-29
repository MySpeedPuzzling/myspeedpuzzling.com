<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CompetitionToolkit;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\FormData\CompetitorPageSettingsFormData;
use SpeedPuzzling\Web\FormType\CompetitorPageSettingsFormType;
use SpeedPuzzling\Web\FormType\ParticipantClaimPolicyFormType;
use SpeedPuzzling\Web\FormData\ParticipantClaimPolicyFormData;
use SpeedPuzzling\Web\Message\ChangeParticipantClaimPolicy;
use SpeedPuzzling\Web\Query\GetEventSetupFacts;
use SpeedPuzzling\Web\Query\GetParticipantClaimPolicy;
use SpeedPuzzling\Web\Query\GetParticipantLinkSummary;
use SpeedPuzzling\Web\Message\ChangeCompetitorPageSettings;
use SpeedPuzzling\Web\Query\GetCompetitionAdvancementSteps;
use SpeedPuzzling\Web\Query\GetCompetitionDisplays;
use SpeedPuzzling\Web\Query\GetCompetitionDivisions;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Query\GetCompetitorPageSettings;
use SpeedPuzzling\Web\Results\CompetitionRoundForManagement;
use SpeedPuzzling\Web\Security\CompetitionToolkitVoter;
use SpeedPuzzling\Web\Value\CompetitionTagPrintKind;
use SpeedPuzzling\Web\Value\CompetitorPageSettings;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplaysPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The competition toolkit's one settings hub of an event (docs/features/competitions-management/toolkit/
 * R-review-and-plan.md §1.4): a card per area - participants & profiles (participant-linking.md §7.5), competitor pages & QR, displays & overlays, standings, divisions, round formats &
 * reveals, judges. Each toolkit package fills its own card partial (templates/competition_toolkit/_card_*.html.twig).
 * Only for whom COMPETITION_TOOLKIT_MANAGE grants (= COMPETITION_EDIT: every organiser of the event, admins).
 *
 * The cards' settings forms post back here (each form under its own name): saved = redirect back, refused = the hub
 * again with 422 (Turbo drops a 200 answer to a full-page POST).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CompetitionToolkitController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private readonly GetCompetitorPageSettings $getCompetitorPageSettings,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly GetCompetitionDisplays $getCompetitionDisplays,
        private readonly CompetitionDisplaysPage $competitionDisplaysPage,
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly GetCompetitionAdvancementSteps $getCompetitionAdvancementSteps,
        private readonly GetParticipantClaimPolicy $getParticipantClaimPolicy,
        private readonly GetParticipantLinkSummary $getParticipantLinkSummary,
        private readonly GetCompetitionDivisions $getCompetitionDivisions,
        private readonly GetEventSetupFacts $getEventSetupFacts,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastroje-udalosti/{competitionId}',
            'en' => '/en/manage-event-toolkit/{competitionId}',
            'es' => '/es/manage-event-toolkit/{competitionId}',
            'ja' => '/ja/manage-event-toolkit/{competitionId}',
            'fr' => '/fr/manage-event-toolkit/{competitionId}',
            'de' => '/de/manage-event-toolkit/{competitionId}',
        ],
        name: 'competition_toolkit',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $competitionId);

        $rounds = $this->getCompetitionRoundsForManagement->ofCompetition($competitionId);

        // Participants & profiles (participant-linking.md §7.5): the claim policy radios
        $claimPolicy = $this->getParticipantClaimPolicy->of($competitionId);
        $claimPolicyForm = $this->createForm(
            ParticipantClaimPolicyFormType::class,
            ParticipantClaimPolicyFormData::fromStored($claimPolicy['stored']),
            ['action' => $request->getRequestUri()],
        );
        $claimPolicyForm->handleRequest($request);

        if ($claimPolicyForm->isSubmitted() && $claimPolicyForm->isValid()) {
            $this->messageBus->dispatch(new ChangeParticipantClaimPolicy($competitionId, $claimPolicyForm->getData()->toPolicy()));

            $this->addFlash('success', $this->translator->trans('participant_linking.hub.saved'));
            $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'participant-links');

            return $this->redirect($request->getRequestUri());
        }

        // Competitor pages & QR are for in-person events (an online round has its own finish flow)
        $competitorPagesForm = null;
        $competitorPageSettings = null;

        if ($competition->isOnline === false) {
            $competitorPageSettings = $this->getCompetitorPageSettings->of($competitionId);
            $competitorPagesForm = $this->createForm(
                CompetitorPageSettingsFormType::class,
                CompetitorPageSettingsFormData::fromSettings($competitorPageSettings),
                ['action' => $request->getRequestUri()],
            );
            $competitorPagesForm->handleRequest($request);

            if ($competitorPagesForm->isSubmitted() && $competitorPagesForm->isValid()) {
                $this->messageBus->dispatch(new ChangeCompetitorPageSettings(
                    $competitionId,
                    $competitorPagesForm->getData()->toSettings(),
                ));

                $this->addFlash('success', $this->translator->trans('competitor_page.settings.saved'));
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'tool-competitor-pages');

                return $this->redirect($request->getRequestUri());
            }
        }

        $displays = $this->getCompetitionDisplays->ofCompetition($competitionId);

        // A refused form answers 422 (render() sets it when handed the form itself)
        $response = $this->render('competition_toolkit/hub.html.twig', [
            'competition' => $competition,
            'rounds' => $rounds,
            'claim_policy_form' => $claimPolicyForm,
            'claim_policy' => $claimPolicy,
            'link_summary' => $this->getParticipantLinkSummary->of($competitionId),
            'competitor_pages_form' => $competitorPagesForm,
            // "Print tags": the kind the saved QR mode prints first (CompetitionTagPrintKind::defaultFor())
            'print_tags_kind' => $competitorPageSettings !== null ? self::printTagsKind($competitorPageSettings, $rounds) : null,
            // Displays & overlays: the card's own forms post to their controllers and come back here
            'displays' => $displays,
            'other_displays' => $this->competitionDisplaysPage->displaysOfOtherEvents($competitionId, count($displays)),
            'has_other_events' => $displays !== [] && $this->competitionDisplaysPage->hasOtherEvents($competitionId),
            'add_display_form' => $this->competitionDisplaysPage->addForm($request, $competitionId, $request->getRequestUri())->createView(),
            'displays_return' => $request->getRequestUri(),
            // Standings & bracket: the list, managed on competition_standings_manage
            'standings' => $this->getCompetitionStandings->ofCompetition($competitionId),
            // ... and the advancement steps, managed on competition_advancement_steps_manage (A8)
            'advancement_steps' => $this->getCompetitionAdvancementSteps->ofCompetition($competitionId),
            // Divisions (shared-puzzles-and-divisions.md D1), managed on competition_divisions
            'divisions' => $this->getCompetitionDivisions->ofCompetition($competitionId),
            'referees' => $this->getEventSetupFacts->of($competitionId)->referees,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * @param array<CompetitionRoundForManagement> $rounds
     */
    private static function printTagsKind(CompetitorPageSettings $settings, array $rounds): string
    {
        $pairsAndTeamsOnly = $rounds !== [] && array_all($rounds, static fn (CompetitionRoundForManagement $round): bool => $round->category !== RoundCategory::Solo);

        return CompetitionTagPrintKind::defaultFor($settings->qrTagMode, $pairsAndTeamsOnly)->value;
    }
}
