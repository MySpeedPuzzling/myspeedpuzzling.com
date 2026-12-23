<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\UnpublishRoundResults;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueNights;
use SpeedPuzzling\Web\Services\Leagues\LeagueNightTitle;
use SpeedPuzzling\Web\Services\Leagues\LeagueRoundRights;
use SpeedPuzzling\Web\Services\Leagues\LeagueWeekRows;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundDecided;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Publishes (or takes back) the results of ONE night of the league from the league's own pages - how a league's manager does
 * it, who never opens the event's Results desk (docs/features/leagues/managers.md). LEAGUE_MANAGE, and the night is in THIS
 * league and its results are the viewer's to work with (LeagueRoundRights) - read again on every press. The same messages and
 * live signals as the desk (PublishRoundResultsController); a puzzle the stopwatch missed is never revealed from here - that
 * is the event's. Nor does a league's manager publish an online night before its hosts decided every result
 * (OnlineRoundDecided): what waits there, they do not see. An organiser of the event publishes at any time, as on the desk.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PublishLeagueNightResultsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private readonly LeagueRoundRights $leagueRoundRights,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineRoundDecided $onlineRoundDecided,
        private readonly LeagueNights $leagueNights,
        private readonly LeagueNightTitle $leagueNightTitle,
        private readonly OfficialResultsLiveUpdates $liveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/vecery/{roundId}/vysledky',
            'en' => '/en/manage-league/{leagueId}/nights/{roundId}/results',
            'es' => '/es/manage-league/{leagueId}/nights/{roundId}/results',
            'ja' => '/ja/manage-league/{leagueId}/nights/{roundId}/results',
            'fr' => '/fr/manage-league/{leagueId}/nights/{roundId}/results',
            'de' => '/de/manage-league/{leagueId}/nights/{roundId}/results',
        ],
        name: 'league_night_results',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $roundId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-night-results-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $league = $this->leagueRepository->get($leagueId);
        $round = array_find($this->leagueWeekRoundRepository->ofLeague($league), static fn (LeagueWeekRound $night): bool => $night->round->id->toString() === strtolower($roundId))?->round;

        if ($playerId === null || $round === null || $this->leagueRoundRights->mayWorkWithResults($playerId, $leagueId, $round->id->toString(), $round->competition->id->toString()) === false) {
            throw $this->createAccessDeniedException();
        }

        $roundId = $round->id->toString();
        $competitionId = $round->competition->id->toString();

        $waits = $request->request->getBoolean('publish')
            && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false
            && $this->onlineRoundDecided->check($round) === false;

        if ($waits) {
            $this->addFlash('warning', $this->translator->trans('league_manage.managers.online_night_waits'));
        } elseif ($request->request->getBoolean('publish')) {
            // The first publish of an unboxed round lets its pictures out - read before the dispatch
            $picturesComeOut = $round->keepsPicturesUnboxed();
            $released = $this->messageBus->dispatch(new PublishRoundResults($competitionId, $roundId))->last(HandledStamp::class)?->getResult();
            $this->liveUpdates->roundChanged($roundId);
            $this->liveUpdates->entriesChanged($roundId, array_values(array_filter(is_array($released) ? $released : [], is_string(...))));

            if ($picturesComeOut) {
                $this->liveUpdates->puzzlesRevealed($roundId);
            }

            $this->addFlash('success', $this->translator->trans('league_manage.night.published_done', ['%night%' => $this->nameOf($league, $playerId, $roundId)]));
        } else {
            $this->messageBus->dispatch(new UnpublishRoundResults($competitionId, $roundId));
            $this->liveUpdates->roundChanged($roundId);
            $this->addFlash('success', $this->translator->trans('league_manage.night.unpublished_done', ['%night%' => $this->nameOf($league, $playerId, $roundId)]));
        }

        // The page opens at the night, wherever it stands there now
        $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, LeagueWeekRows::anchor($roundId));
        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        return $returnUrl !== null
            ? $this->redirect($returnUrl->path, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('league_weeks', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }

    /**
     * "Maplewood Taproom, Competitive, Wed, 7 Oct" - as the row the page opens at says it
     */
    private function nameOf(League $league, string $playerId, string $roundId): string
    {
        $divisions = [];
        $shown = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $night) {
            if ($night->round->id->toString() === $roundId) {
                $shown = [...$shown, $night->week->name ?? '', $night->place ?? ''];

                if ($night->leagueDivision !== null) {
                    $divisions[] = $night->leagueDivision->name;
                }
            }
        }

        return $this->leagueNightTitle->of(
            $this->leagueNights->of($league->id->toString(), $playerId, [$roundId => [...$divisions, ...$shown]])[$roundId],
            array_values(array_unique($divisions)),
            withTime: false,
        );
    }
}
