<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\ParticipantImportNotApplicable;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ImportLeagueRoster;
use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterImported;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\LeagueRosterPlanner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Import" on a league roster's preview: the form carries the plan's fingerprint; ImportLeagueRoster plans again under
 * the locks and writes only that plan (docs/features/leagues/roster-import.md "Confirm"). Every venue event must be
 * the organiser's to edit. Every answer is a 303.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueRosterConfirmController extends AbstractController
{
    public function __construct(
        private readonly GetLeagueRosterTargets $getLeagueRosterTargets,
        private readonly ParticipantImportStash $stash,
        private readonly LeagueRosterPlanner $planner,
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/soupiska/{token}/potvrdit',
            'en' => '/en/manage-league/{leagueId}/roster/{token}/confirm',
            'es' => '/es/manage-league/{leagueId}/roster/{token}/confirm',
            'ja' => '/ja/manage-league/{leagueId}/roster/{token}/confirm',
            'fr' => '/fr/manage-league/{leagueId}/roster/{token}/confirm',
            'de' => '/de/manage-league/{leagueId}/roster/{token}/confirm',
        ],
        name: 'league_roster_confirm',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}', 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $token): Response
    {
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);
        $scope = ParticipantImportStash::leagueScope($leagueId);
        $back = $this->redirectToRoute('league_roster_preview', ['leagueId' => $leagueId, 'token' => $token], Response::HTTP_SEE_OTHER);

        if (!$this->isCsrfTokenValid(LeagueRosterPreviewController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->addFlash('danger', $this->translator->trans('league_roster.preview.expired'));

            return $back;
        }

        $stashed = $this->stash->describe($token, $scope);
        $roster = $stashed !== null && $stashed->appliedAt === null ? $this->stash->roster($token, $scope) : null;

        if ($roster === null) {
            $this->addFlash('warning', $this->translator->trans('league_roster.preview.gone'));

            return $this->redirectToRoute('league_roster_import', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
        }

        $choices = $this->stash->choices($token, $scope);
        $plan = $this->planner->plan($roster, $this->getLeagueRosterTargets->byId($leagueId), $choices);
        $competitionIds = [];

        foreach ($plan->events as $event) {
            if (!$this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $event->event->id)) {
                $this->addFlash('danger', $this->translator->trans('league_roster.preview.not_editable', ['%events%' => $event->event->name]));

                return $back;
            }

            $competitionIds[] = $event->event->id;
        }

        try {
            $imported = $this->messageBus->dispatch(new ImportLeagueRoster(
                leagueId: $leagueId,
                roster: $roster,
                choices: $choices,
                competitionIds: $competitionIds,
                expectedFingerprint: $request->request->getString('fingerprint'),
            ))->last(HandledStamp::class)?->getResult();
        } catch (ParticipantImportPreviewStale) {
            $this->addFlash('warning', $this->translator->trans('league_roster.preview.stale'));

            return $back;
        } catch (ParticipantImportNotApplicable | LeagueInputRefused | LeagueLinkRefused) {
            $this->addFlash('danger', $this->translator->trans('league_roster.preview.not_applicable'));

            return $back;
        }

        $this->leagueLiveUpdates->changed($leagueId);
        $this->stash->markApplied($token, $scope);

        if ($imported instanceof LeagueRosterImported) {
            $this->addFlash('success', $this->translator->trans('league_roster.done', [
                '%created%' => $imported->created,
                '%updated%' => $imported->updated,
                '%people%' => $imported->peopleAdded,
            ]));

            if ($imported->skippedRemoved !== []) {
                $this->addFlash('warning', $this->translator->trans('league_roster.skipped_removed', [
                    '%count%' => count($imported->skippedRemoved),
                    '%tickets%' => implode(', ', $imported->skippedRemoved),
                ]));
            }
        }

        return $this->redirectToRoute('league_roster_import', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
