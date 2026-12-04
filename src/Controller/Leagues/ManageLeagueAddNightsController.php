<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueCandidateRound;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueCandidateRounds;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add these nights to my league" (plan v2 ORG `league_add_rounds?competition=`): the nights of one event the league
 * does not hold yet, each ticked by default, with its division and its week - "automatic" lets AddRoundsToLeague place
 * it (J15, Q17: a make-up first by its puzzle - the earlier week whose puzzle it is, when the puzzle is not one of its
 * own week's - else the week its day falls in, else a new week); or a week chosen by hand, also as a make-up ("Add a
 * make-up night": the night is added to its event first, then put here into the week it makes up for).
 *
 * The event needs COMPETITION_EDIT too: a league takes a night of an event outside its home when its organiser edits
 * that event (J16); the handler checks it again.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueAddNightsController extends AbstractController
{
    public const string AUTOMATIC = 'auto';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWeekRepository $leagueWeekRepository,
        private readonly LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private readonly LeagueDivisionRepository $leagueDivisionRepository,
        private readonly LeagueCandidateRounds $leagueCandidateRounds,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/pridat-vecery',
            'en' => '/en/manage-league/{leagueId}/add-nights',
            'es' => '/es/manage-league/{leagueId}/add-nights',
            'ja' => '/ja/manage-league/{leagueId}/add-nights',
            'fr' => '/fr/manage-league/{leagueId}/add-nights',
            'de' => '/de/manage-league/{leagueId}/add-nights',
        ],
        name: 'league_add_rounds',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $competitionId = strtolower($request->query->getString('competition'));

        if (preg_match('/^' . FirstTryConflictsController::ID_REQUIREMENT . '$/', $competitionId) !== 1) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        try {
            $competition = $this->getCompetitionEvents->byId($competitionId);
        } catch (CompetitionNotFound) {
            throw $this->createNotFoundException();
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        $league = $this->leagueRepository->get($leagueId);
        $weeks = $this->leagueWeekRepository->ofLeague($league);
        $divisions = $this->leagueDivisionRepository->ofLeague($league);
        $inLeague = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $inLeague[$weekRound->round->id->toString()] = true;
        }

        $rounds = array_values(array_filter(
            $this->leagueCandidateRounds->of($league, $playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), $competitionId),
            static fn (LeagueCandidateRound $round): bool => !isset($inLeague[$round->roundId]),
        ));
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-add-nights-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $toAdd = self::submitted($request, $rounds, $weeks, $divisions);

            if ($toAdd === []) {
                $error = $this->translator->trans('league_manage.add_nights.nothing_ticked');
            } else {
                try {
                    $this->messageBus->dispatch(new AddRoundsToLeague($leagueId, $toAdd, $playerId));
                    $this->leagueLiveUpdates->changed($leagueId);
                    $this->addFlash('success', $this->translator->trans('league_manage.add_nights.added', ['%count%' => count($toAdd)]));

                    return $this->redirectToRoute('league_weeks', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
                } catch (LeagueRoundRefused $refused) {
                    $error = $this->translator->trans('league_manage.weeks.round_refused.' . $refused->reason);
                } catch (LeagueInputRefused $refused) {
                    $error = $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => $refused->field === 'weeks' ? League::MAX_WEEKS : League::MAX_WEEK_ROUNDS]);
                } catch (LeagueAccessDenied) {
                    $error = $this->translator->trans('league_manage.weeks.round_not_yours');
                }
            }
        }

        $response = $this->render('league_manage/add_nights.html.twig', [
            'league' => $league,
            'competition' => $competition,
            'rounds' => $rounds,
            'weeks' => $weeks,
            'divisions' => $divisions,
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * The ticked nights, each into its week (automatic = null) for its division ("all" = one per division).
     *
     * @param list<LeagueCandidateRound> $rounds
     * @param list<LeagueWeek> $weeks
     * @param list<LeagueDivision> $divisions
     *
     * @return list<LeagueRoundToAdd>
     */
    private static function submitted(Request $request, array $rounds, array $weeks, array $divisions): array
    {
        $posted = $request->request->all('nights');
        $weekIds = array_map(static fn (LeagueWeek $week): string => $week->id->toString(), $weeks);
        $divisionIds = array_map(static fn (LeagueDivision $division): string => $division->id->toString(), $divisions);
        $toAdd = [];

        foreach ($rounds as $round) {
            $night = $posted[$round->roundId] ?? null;

            if (!is_array($night) || ($night['add'] ?? '') !== '1') {
                continue;
            }

            $weekId = is_string($night['weekId'] ?? null) && in_array($night['weekId'], $weekIds, true) ? $night['weekId'] : null;
            $division = is_string($night['divisionId'] ?? null) ? $night['divisionId'] : '';
            $chosenDivisions = $division === ManageLeagueWeeksController::ALL_DIVISIONS ? $divisionIds : [$division !== '' ? $division : null];
            // A make-up is chosen with its week; "automatic" decides it by the puzzle
            $makeUp = $weekId !== null && ($night['makeUp'] ?? '') === '1';

            foreach ($chosenDivisions === [] ? [null] : $chosenDivisions as $divisionId) {
                $toAdd[] = new LeagueRoundToAdd(new LeagueWeekRoundSetting($round->roundId, $divisionId, $makeUp), $weekId);
            }
        }

        return $toAdd;
    }
}
