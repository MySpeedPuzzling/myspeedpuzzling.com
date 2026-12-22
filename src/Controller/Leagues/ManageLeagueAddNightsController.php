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
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionEventDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueCandidateRound;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\Leagues\LeagueCandidateRounds;
use SpeedPuzzling\Web\Services\Leagues\LeagueEventDivisionMapping;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueNightPlacement;
use SpeedPuzzling\Web\Services\Leagues\LeagueWeekRows;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueDivisionOfNight;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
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
    // "A new week of its own" (moving-divisions.md Part 5)
    public const string NEW_WEEK = 'new';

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
        private readonly EventsPageDates $eventsPageDates,
        private readonly TranslatorInterface $translator,
        private readonly LeagueNightPlacement $leagueNightPlacement,
        private readonly LeagueWords $leagueWords,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionRoundDivisionRepository $competitionRoundDivisionRepository,
        private readonly LeagueDivisionEventDivisionRepository $leagueDivisionEventDivisionRepository,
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
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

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
        $choices = self::choices($rounds, $divisions, null, $this->nightsOfAllDivisions($league, $competitionId, $divisions));

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-add-nights-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $choices = self::choices($rounds, $divisions, $request->request->all('nights'), []);
            $toAdd = self::toAdd($rounds, $choices, $weeks, $divisions);
            $withoutDivision = $divisions === [] ? [] : array_filter($rounds, static fn (LeagueCandidateRound $round): bool => $choices[$round->roundId]['add'] && $choices[$round->roundId]['divisionId'] === '');

            if ($toAdd === []) {
                $error = $this->translator->trans('league_manage.add_nights.nothing_ticked');
            } elseif ($withoutDivision !== []) {
                $error = $this->translator->trans('league_manage.add_nights.division_missing', [
                    '%nights%' => implode('; ', array_map(fn (LeagueCandidateRound $round): string => $this->eventsPageDates->format($round->localDay(), 'MMMEd') . ', ' . $round->roundName, $withoutDivision)),
                ]);
            } else {
                try {
                    /** @var list<array{roundId: string, weekId: string}> $makeUps */
                    $makeUps = $this->messageBus->dispatch(new AddRoundsToLeague($leagueId, $toAdd, $playerId))->last(HandledStamp::class)?->getResult() ?? [];
                    $this->leagueLiveUpdates->changed($leagueId);
                    $this->tell($league, $toAdd, $makeUps);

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
            'placements' => $this->placements($league, $rounds, $choices, $weeks, $divisions),
            'league' => $league,
            'competition' => $competition,
            'rounds' => $rounds,
            'choices' => $choices,
            'weeks' => $weeks,
            'divisions' => $divisions,
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * "16 nights added." - and those that became make-ups, with the way to the first of them
     *
     * @param list<LeagueRoundToAdd> $added
     * @param list<array{roundId: string, weekId: string}> $makeUps
     */
    private function tell(League $league, array $added, array $makeUps): void
    {
        // A night of all divisions is one night
        $nights = count(array_unique(array_map(static fn (LeagueRoundToAdd $one): string => $one->round->roundId, $added)));
        $weekOfNight = array_column($makeUps, 'weekId', 'roundId');

        if ($weekOfNight === []) {
            $this->addFlash('success', $this->translator->trans('league_manage.add_nights.added', ['%count%' => $nights]));

            return;
        }

        $weeks = [];

        foreach ($this->leagueWeekRepository->ofLeague($league) as $week) {
            if (in_array($week->id->toString(), $weekOfNight, true)) {
                $weeks[] = $week->name ?? $this->leagueWords->trans('league_manage.week_label', $league->rules()->seasonWord, ['%n%' => $week->position]);
            }
        }

        $this->addFlash(ManageLeagueWeeksController::NOTICE_FLASH, [
            'title' => $this->translator->trans('league_manage.add_nights.added', ['%count%' => $nights]),
            'text' => $this->leagueWords->trans('league_manage.add_nights.added_make_ups', $league->rules()->seasonWord, ['%count%' => count($weekOfNight), '%weeks%' => implode(', ', $weeks)]),
            'url' => $this->generateUrl('league_weeks', ['leagueId' => $league->id->toString()]) . '#' . LeagueWeekRows::anchor($makeUps[0]['roundId']),
            'link' => $this->translator->trans('organizer.show'),
        ]);
    }

    /**
     * Where "Choose for me" puts each ticked night (LeagueNightPlacement, the rule saving uses), shown before saving: round
     * id => the week's position and first day, new or a make-up. Nothing when the choices would be refused - saving says why.
     *
     * @param list<LeagueCandidateRound> $rounds
     * @param array<string, array{add: bool, divisionId: string, weekId: string, makeUp: bool}> $choices
     * @param list<LeagueWeek> $weeks
     * @param list<LeagueDivision> $divisions
     *
     * @return array<string, array{position: int, name: null|string, startsOn: null|\DateTimeImmutable, newWeek: bool, makeUp: bool}>
     */
    private function placements(League $league, array $rounds, array $choices, array $weeks, array $divisions): array
    {
        $toAdd = self::toAdd($rounds, $choices, $weeks, $divisions);

        if ($toAdd === []) {
            return [];
        }

        try {
            $plan = $this->leagueNightPlacement->plan($league, $weeks, $this->leagueWeekRoundRepository->ofLeague($league), $toAdd);
        } catch (LeagueRoundRefused | LeagueInputRefused) {
            return [];
        }

        // The weeks as they will be numbered: a new week takes its place among the dated ones
        $positions = LeagueNightPlacement::positions($plan['weeks']);
        $placements = [];

        foreach ($plan['placed'] as $placed) {
            $placements[$placed->round->roundId] ??= [
                'position' => $positions[$placed->week->id->toString()],
                'name' => $placed->week->name,
                'startsOn' => $placed->week->startsOn,
                'newWeek' => $placed->newWeek,
                'makeUp' => $placed->round->makeUp,
            ];
        }

        return $placements;
    }

    /**
     * The event's nights whose divisions are all divisions of the league (mapped, or of the same name): "All divisions"
     * is chosen for them (moving-divisions.md Part 5).
     *
     * @param list<LeagueDivision> $divisions
     *
     * @return array<string, true> round id
     */
    private function nightsOfAllDivisions(League $league, string $competitionId, array $divisions): array
    {
        if (count($divisions) < 2) {
            return [];
        }

        $mapped = [];

        foreach ($this->leagueDivisionEventDivisionRepository->ofLeague($league) as $mapping) {
            $mapped[$mapping->competitionDivision->id->toString()] = $mapping->leagueDivision->id->toString();
        }

        $leagueDivisions = array_map(static fn (LeagueDivision $division): array => ['id' => $division->id->toString(), 'name' => $division->name, 'shortName' => $division->shortName], $divisions);
        $ofRound = [];

        foreach ($this->competitionRoundDivisionRepository->ofCompetition($this->competitionRepository->get($competitionId)) as $roundDivision) {
            $division = $roundDivision->division;
            $ofRound[$roundDivision->round->id->toString()][] = $mapped[$division->id->toString()] ?? LeagueEventDivisionMapping::match($leagueDivisions, $division->name, $division->shortName);
        }

        $nights = [];

        foreach ($ofRound as $roundId => $leagueDivisionIds) {
            if (!in_array(null, $leagueDivisionIds, true) && count(array_unique($leagueDivisionIds)) >= 2) {
                $nights[$roundId] = true;
            }
        }

        return $nights;
    }

    /**
     * What the page shows for each night: ticked, for the division its name speaks of (all of them for a night of the
     * league's divisions) - after a refused save what was chosen.
     *
     * @param list<LeagueCandidateRound> $rounds
     * @param list<LeagueDivision> $divisions
     * @param null|array<array-key, mixed> $posted
     * @param array<string, true> $ofAllDivisions
     *
     * @return array<string, array{add: bool, divisionId: string, weekId: string, makeUp: bool}>
     */
    private static function choices(array $rounds, array $divisions, null|array $posted, array $ofAllDivisions): array
    {
        $names = [];

        foreach ($divisions as $division) {
            $names[$division->id->toString()] = $division->name;
        }

        $choices = [];

        foreach ($rounds as $round) {
            if ($posted === null) {
                $divisionId = isset($ofAllDivisions[$round->roundId]) ? ManageLeagueWeeksController::ALL_DIVISIONS : LeagueDivisionOfNight::of($round->roundName, $names) ?? '';
                $choices[$round->roundId] = ['add' => true, 'divisionId' => $divisionId, 'weekId' => self::AUTOMATIC, 'makeUp' => false];

                continue;
            }

            $night = is_array($posted[$round->roundId] ?? null) ? $posted[$round->roundId] : [];
            $choices[$round->roundId] = [
                'add' => ($night['add'] ?? '') === '1',
                'divisionId' => is_string($night['divisionId'] ?? null) ? $night['divisionId'] : '',
                'weekId' => is_string($night['weekId'] ?? null) ? $night['weekId'] : self::AUTOMATIC,
                'makeUp' => ($night['makeUp'] ?? '') === '1',
            ];
        }

        return $choices;
    }

    /**
     * The ticked nights, each into its week (automatic = null) for its division ("all" = one per division).
     *
     * @param list<LeagueCandidateRound> $rounds
     * @param array<string, array{add: bool, divisionId: string, weekId: string, makeUp: bool}> $choices
     * @param list<LeagueWeek> $weeks
     * @param list<LeagueDivision> $divisions
     *
     * @return list<LeagueRoundToAdd>
     */
    private static function toAdd(array $rounds, array $choices, array $weeks, array $divisions): array
    {
        $weekIds = array_map(static fn (LeagueWeek $week): string => $week->id->toString(), $weeks);
        $divisionIds = array_map(static fn (LeagueDivision $division): string => $division->id->toString(), $divisions);
        $toAdd = [];

        foreach ($rounds as $round) {
            $choice = $choices[$round->roundId];

            if (!$choice['add']) {
                continue;
            }

            $weekId = in_array($choice['weekId'], $weekIds, true) ? $choice['weekId'] : null;
            $newWeek = $choice['weekId'] === self::NEW_WEEK;
            $division = $choice['divisionId'];
            $chosenDivisions = $division === ManageLeagueWeeksController::ALL_DIVISIONS ? $divisionIds : [$division !== '' ? $division : null];

            foreach ($chosenDivisions === [] ? [null] : $chosenDivisions as $divisionId) {
                // A make-up is chosen with its week; "automatic" decides it by the puzzle
                $toAdd[] = new LeagueRoundToAdd(new LeagueWeekRoundSetting($round->roundId, $divisionId, $weekId !== null && $choice['makeUp']), $weekId, $newWeek);
            }
        }

        return $toAdd;
    }
}
