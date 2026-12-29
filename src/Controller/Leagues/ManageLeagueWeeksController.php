<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNightStartRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\LeagueWeeksChanged;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueCandidateRound;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNight;
use SpeedPuzzling\Web\Services\Leagues\LeagueCandidateRounds;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueNights;
use SpeedPuzzling\Web\Services\Leagues\LeagueNightStarts;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Services\OrganizerMoment;
use SpeedPuzzling\Web\Value\League\LeagueNightStart;
use SpeedPuzzling\Web\Services\Leagues\LeagueWeekRows;
use SpeedPuzzling\Web\Services\Leagues\LeagueWeeksChange;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeeksVersion;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's weeks (plan v2 ORG `league_weeks`): each week with its name, first day and whether it counts, and the
 * nights in it per division - a night shared by two divisions is put in once per division, a make-up night is marked
 * so (the week it sits in is the week it makes up for), and each night's place and side (J16: an event holding several
 * places - ROSTER enters a team only into its own place's nights). A night picks one of its event's places (never a
 * free text that would split a place in two); a new place comes with a night added, and "Places" renames a place for
 * every night of it at once. Nights come from the events under the league's home and from
 * any event the organiser may edit (J16); each shows its puzzles (a pool for a rotation night).
 *
 * Saved whole (SetLeagueWeeks) against the version read with the page (`version`, LeagueWeeksVersion): a change by
 * somebody else since answers 409 with the page read again. Every night already in a week rides along in the form, also
 * one of an event the organiser cannot edit - nothing is dropped by a save that did not touch it.
 *
 * A night's "Edit" also carries its date and start time (LeagueNightStarts): checked before anything is saved (a day or
 * time that cannot be, 422 on the night), written after the weeks by the event's own round edit, one night at a time -
 * the league lock and then the event's, never one inside the other. A night whose new day would show a secret puzzle
 * earlier keeps its day and is named in a warning (the round's own page asks first).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueWeeksController extends AbstractController
{
    public const string ALL_DIVISIONS = 'all';

    /** Where the page lands after a save: the id of what changed (organizer_landing_controller.js) */
    public const string LANDING_FLASH = 'organizer_landing';
    // What a save did, with the way to what comes next: {title, text, url, link} (league_manage/_layout.html.twig)
    public const string NOTICE_FLASH = 'organizer_notice';

    private const string ADD_FIELD = 'add.roundId';

    /** CompetitionRoundFormData's limit on a round's name */
    private const int ROUND_NAME_MAX_LENGTH = 250;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWeekRepository $leagueWeekRepository,
        private readonly LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private readonly LeagueDivisionRepository $leagueDivisionRepository,
        private readonly LeagueGroupRepository $leagueGroupRepository,
        private readonly LeagueCandidateRounds $leagueCandidateRounds,
        private readonly LeagueNights $leagueNights,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueWeeksChange $leagueWeeksChange,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly OrganizerMoment $organizerMoment,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private readonly LeagueWords $leagueWords,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tydny',
            'en' => '/en/manage-league/{leagueId}/weeks',
            'es' => '/es/manage-league/{leagueId}/weeks',
            'ja' => '/ja/manage-league/{leagueId}/weeks',
            'fr' => '/fr/manage-league/{leagueId}/weeks',
            'de' => '/de/manage-league/{leagueId}/weeks',
        ],
        name: 'league_weeks',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        $league = $this->leagueRepository->get($leagueId);
        $weeks = $this->leagueWeekRepository->ofLeague($league);
        $weekRounds = $this->leagueWeekRoundRepository->ofLeague($league);
        $divisions = $this->leagueDivisionRepository->ofLeague($league);
        $version = LeagueWeeksVersion::of(LeagueWeeksVersion::settingsOf($weeks, $weekRounds));
        $savedRows = self::rowsOf($weeks, $weekRounds);
        $rows = $savedRows;
        $refused = null;
        $refusedRoundId = null;
        // A refused date or start time is said at its field: 'day' | 'time'
        $refusedStartField = null;
        $labels = [];
        $rounds = LeagueNightStarts::roundsOf($weekRounds);
        // A night's date and time as typed - shown again by a refused save
        $typedStarts = [];
        // The "Add a night" panel that asks for more: its week and what was chosen there
        $add = null;
        $error = null;
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-weeks-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $divisionIds = array_map(static fn (LeagueDivision $division): string => $division->id->toString(), $divisions);
            $settings = self::renamed(self::submitted($request, $divisionIds), $request, self::eventOfRounds($weekRounds));
            // Read before the save changes the nights' places in this request's entities
            $titleRenames = $this->nightTitleRenames($request, $weekRounds);
            $placesBefore = self::placesOf($weekRounds);

            foreach ($weekRounds as $weekRound) {
                $labels[$weekRound->round->id->toString()] = $this->leagueWeeksChange->labelOf($weekRound);
            }

            $names = self::nightNames($weekRounds);

            $typedStarts = LeagueNightStarts::typed($request->request->all('weeks'), $rounds);
            // The rest of an evening moved along ("Also move …")
            $startsToSave = LeagueNightStarts::withPartners($typedStarts, $request->request->all('weeks'), $rounds);

            try {
                $add = self::addWithoutNight($request);

                if ($add !== null) {
                    throw new LeagueInputRefused(self::ADD_FIELD, LeagueInputRefused::EMPTY);
                }

                // Before anything is written: a day or time that cannot be is said on its night
                // (a night's day and start time are its event's: only whoever edits the event moves them)
                $mayEdit = fn (CompetitionRound $round): bool => $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $round->competition->id->toString());
                $starts = LeagueNightStarts::changes($startsToSave, $rounds, $mayEdit);

                $this->messageBus->dispatch(new SetLeagueWeeks(
                    leagueId: $leagueId,
                    weeks: $settings,
                    expectedVersion: $request->request->getString('version'),
                    actingPlayerId: $playerId,
                ));

                // A renamed place renames it in its nights' titles too (each event's own round edit, after the league's)
                foreach ($titleRenames as $titleRename) {
                    try {
                        $this->messageBus->dispatch($titleRename);
                    } catch (HandlerFailedException $failed) {
                        // The places are saved - a title left as it was is no reason to fail the save
                        $this->logger->warning('A league night title kept its old place name', ['exception' => $failed, 'round' => $titleRename->roundId]);
                    }
                }

                $weekRoundsAfter = $this->leagueWeekRoundRepository->ofLeague($league);
                $rowsAfter = self::rowsOf($this->leagueWeekRepository->ofLeague($league), $weekRoundsAfter);
                // A night whose day is not known yet moved to another week goes along with its start (RoundDay)
                $moved = $this->saveStarts(LeagueNightStarts::withWeekMoves($starts, $savedRows, $rowsAfter, $rounds, $mayEdit), $rounds, $labels, $names);
                $this->leagueLiveUpdates->changed($leagueId);
                $change = $this->leagueWeeksChange->of(
                    $savedRows,
                    $rowsAfter,
                    [...$weekRounds, ...$weekRoundsAfter],
                    self::changedPlaces($request, $placesBefore),
                    $league->rules()->seasonWord,
                );

                // A new day said on its own, or after what else changed
                if ($moved !== []) {
                    $change = $change['target'] === ''
                        ? ['message' => implode(' ', array_column($moved, 'message')), 'target' => $moved[0]['target']]
                        : ['message' => $change['message'] . ' ' . implode(' ', array_column($moved, 'message')), 'target' => $change['target']];
                }

                $this->addFlash('success', $change['message']);

                $this->addFlash(self::LANDING_FLASH, $change['target']);

                return $this->redirectToRoute('league_weeks', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueWeeksChanged) {
                // Somebody saved the weeks meanwhile - the page shows what is saved now
                $error = $this->leagueWords->trans('league_manage.weeks.changed_meanwhile', $league->rules()->seasonWord);
                $status = Response::HTTP_CONFLICT;
            } catch (LeagueNightStartRefused $startRefused) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                $rows = self::rowsOfSettings($settings);
                $refusedRoundId = $startRefused->roundId;
                $refusedStartField = $startRefused->reason === LeagueNightStartRefused::DAY ? 'day' : 'time';
                $error = $this->translator->trans('league_manage.weeks.start_refused.' . $startRefused->reason, ['%night%' => $labels[$refusedRoundId] ?? '']);
            } catch (LeagueRoundRefused | LeagueInputRefused | LeagueAccessDenied $refused) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                // What the organiser typed stays on the page; only a 409 shows what is saved now
                $rows = self::rowsOfSettings($settings);
                $refusedRoundId = self::refusedRoundId($refused, $rows, $divisions !== []);
            }
        }

        $sides = $this->leagueGroupRepository->ofLeague($league);
        $pageWeeks = LeagueWeekRows::of($rows, $savedRows, $refusedRoundId);
        $candidates = $this->leagueCandidateRounds->of($league, $playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS));
        $nights = $this->leagueNights->of(
            $leagueId,
            $playerId,
            LeagueWeekRows::shownBeside($pageWeeks, $divisions, $sides, $this->leagueWords, $league->rules()->seasonWord),
            LeagueWeekRows::roundIds($pageWeeks),
        );
        // An id typed by hand must not tell the name or day of somebody else's event (it may be a draft)
        $known = array_fill_keys([
            ...array_map(static fn (LeagueWeekRound $weekRound): string => $weekRound->round->id->toString(), $weekRounds),
            ...array_map(static fn (LeagueCandidateRound $candidate): string => $candidate->roundId, $candidates),
        ], true);
        $nights = array_filter($nights, static fn (LeagueNight $night): bool => $night->mayEdit || isset($known[$night->roundId]));
        $pageWeeks = LeagueWeekRows::inOrder($pageWeeks, $nights, $divisions);

        if ($refused !== null) {
            $refusedNight = match (true) {
                $refusedRoundId === null => '',
                isset($labels[$refusedRoundId]) => $labels[$refusedRoundId],
                isset($nights[$refusedRoundId]) => $this->leagueWeeksChange->labelOfNew($nights[$refusedRoundId]),
                default => '',
            };
            $error = $this->refusalText($refused, $refusedNight, $refusedRoundId !== null ? $this->leagueWeeksChange->weeksOf($refusedRoundId, $savedRows, $league->rules()->seasonWord) : '', $league->homeName());
        }

        // The events a new night can be created at: the ones this league plays at first, the organiser's others apart
        $events = [];
        $otherEvents = [];

        foreach ($nights as $night) {
            if ($night->mayEdit) {
                $events[$night->competitionId] = $night->competitionName;
            }
        }

        foreach ($candidates as $candidate) {
            if (!isset($events[$candidate->competitionId])) {
                $otherEvents[$candidate->competitionId] = $candidate->competitionName;
            }
        }

        // Every week stands there empty (the first division takes the nights out): which nights wait, and where
        $inNoWeek = [];

        if ($weeks !== [] && $weekRounds === []) {
            $weekStarts = array_map(static fn (LeagueWeek $week): null|DateTimeImmutable => $week->startsOn, $weeks);

            foreach ($this->leagueCandidateRounds->forEmptyWeeks($league, $playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), $weekStarts) as $night) {
                $inNoWeek[$night->competitionId] = ['name' => $night->competitionName, 'nights' => ($inNoWeek[$night->competitionId]['nights'] ?? 0) + 1];
            }
        }

        $inWeeks = [];

        foreach ($candidates as $candidate) {
            $inWeeks[$candidate->roundId] = $this->leagueWeeksChange->weeksOf($candidate->roundId, $savedRows, $league->rules()->seasonWord);
        }

        $places = self::placesOf($weekRounds);

        // Named as the nights are: an event the viewer may not know of is not
        foreach ($nights as $night) {
            if (isset($places[$night->competitionId])) {
                $places[$night->competitionId]['name'] = $night->competitionName;
            }
        }

        $response = $this->render('league_manage/weeks.html.twig', [
            'league' => $league,
            'weeks' => $pageWeeks,
            'divisions' => $divisions,
            'sides' => $sides,
            'nights' => $nights,
            // The saved ones: a night with another row stays in the league when one goes (LeagueRounds::assertMayLeave())
            'rows_of_night' => LeagueWeekRows::rowsOfNights($pageWeeks),
            'now' => LeagueNightsNow::of($nights),
            'awards_night' => LeagueNightsNow::awardsNight($nights),
            'places' => $places,
            'candidates' => $candidates,
            'in_weeks' => $inWeeks,
            'in_no_week' => $inNoWeek,
            'events' => $events,
            'other_events' => $otherEvents,
            'add' => $add ?? ($refused === null ? self::addFromAddress($request) : null),
            'refused_round_id' => $refusedRoundId,
            'refused_start_field' => $refusedStartField,
            'typed_starts' => $typedStarts,
            'version' => $version,
            'error' => $error,
            'unsaved' => $status === Response::HTTP_UNPROCESSABLE_ENTITY,
        ], new Response(status: $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * A night as a message names it after its day changed: its place (else its event) and its divisions - "Old Mill
     * Relaxed", two divisions of one evening told apart
     *
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return array<string, string> round id => name
     */
    private static function nightNames(array $weekRounds): array
    {
        $places = [];
        $divisions = [];

        foreach ($weekRounds as $weekRound) {
            $roundId = $weekRound->round->id->toString();
            $place = trim((string) $weekRound->place);
            $places[$roundId] ??= $place !== '' ? $place : $weekRound->round->competition->name;

            if ($weekRound->leagueDivision !== null && !in_array($weekRound->leagueDivision->name, $divisions[$roundId] ?? [], true)) {
                $divisions[$roundId][] = $weekRound->leagueDivision->name;
            }
        }

        return array_map(
            static fn (string $roundId): string => trim($places[$roundId] . ' ' . implode(' & ', $divisions[$roundId] ?? [])),
            array_combine(array_keys($places), array_keys($places)),
        );
    }

    /**
     * The nights' new days and times, each by its event's own round edit after the weeks are saved. A night whose new
     * start would show a secret puzzle earlier keeps its day, named in a warning - the round's own page asks first.
     *
     * @param list<LeagueNightStart> $starts
     * @param array<string, CompetitionRound> $rounds by round id (lower case)
     * @param array<string, string> $labels round id => how a message names the night, as it was
     * @param array<string, string> $names round id => the night by place and divisions ("Old Mill Relaxed")
     *
     * @return list<array{message: string, target: string}> the nights moved
     */
    private function saveStarts(array $starts, array $rounds, array $labels, array $names): array
    {
        $moved = [];

        foreach ($starts as $start) {
            $round = $rounds[$start->roundId];
            $roundId = $round->id->toString();

            try {
                $this->messageBus->dispatch(LeagueNightStarts::edit($round, $start));
            } catch (SecretPuzzlesWouldBeRevealed) {
                $this->addFlash('warning', $this->translator->trans('league_manage.weeks.start_kept_secret', ['%night%' => $labels[$roundId] ?? $round->name]));

                continue;
            }

            // The event's displays show the round's start
            $this->displayLiveUpdates->roundChanged($roundId);
            $moved[] = [
                'message' => $this->translator->trans('league_manage.weeks.done.night_starts', [
                    '%night%' => $names[$roundId] ?? $round->name,
                    '%when%' => $this->organizerMoment->format($start->startsAt, $round->displayTimezone(), $round->isTimezoneAssumed(), $start->timeKnown, $start->dayKnown),
                ]),
                'target' => LeagueWeekRows::anchor($roundId),
            ];
        }

        return $moved;
    }

    private function refusalText(LeagueRoundRefused|LeagueInputRefused|LeagueAccessDenied $refused, string $night, string $savedIn, string $home): string
    {
        if ($refused instanceof LeagueRoundRefused) {
            // A night that is gone has no name any more
            $named = $night !== '' && ($refused->reason !== LeagueRoundRefused::DUPLICATE || $savedIn !== '');

            return $this->translator->trans('league_manage.weeks.round_refused.' . ($named ? 'named.' : '') . $refused->reason, ['%night%' => $night, '%week%' => $savedIn]);
        }

        if ($refused instanceof LeagueAccessDenied) {
            return $this->translator->trans('league_manage.weeks.round_not_yours');
        }

        if ($refused->field === self::ADD_FIELD) {
            return $this->translator->trans('league_manage.weeks.night_required');
        }

        if ($refused->reason === LeagueInputRefused::DIVISION_REQUIRED && $night !== '') {
            return $this->translator->trans('league_manage.weeks.division_required', ['%night%' => $night]);
        }

        return $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => match ($refused->field) {
            'weeks' => League::MAX_WEEKS,
            'place' => LeagueWeekRound::PLACE_MAX_LENGTH,
            default => League::MAX_WEEK_ROUNDS,
        }, '%home%' => $home]);
    }

    /**
     * The night a refusal is about: the named one, or the first without a division in a league that has them
     *
     * @param list<array{rounds: list<array{roundId: string, divisionId: null|string, ...}>, ...}> $rows
     */
    private static function refusedRoundId(LeagueRoundRefused|LeagueInputRefused|LeagueAccessDenied $refused, array $rows, bool $hasDivisions): null|string
    {
        if ($refused instanceof LeagueRoundRefused) {
            return strtolower($refused->roundId);
        }

        if ($hasDivisions && $refused instanceof LeagueInputRefused && $refused->reason === LeagueInputRefused::DIVISION_REQUIRED) {
            foreach ($rows as $row) {
                foreach ($row['rounds'] as $round) {
                    if ($round['divisionId'] === null) {
                        return strtolower($round['roundId']);
                    }
                }
            }
        }

        return null;
    }

    /**
     * The "Add the night" button pressed with no night chosen (`add[go]`): its week and what was chosen there
     *
     * @return null|array{week: string, divisionIds: list<string>, place: string, sideId: string, makeUp: bool}
     */
    private static function addWithoutNight(Request $request): null|array
    {
        foreach ($request->request->all('weeks') as $week) {
            $add = is_array($week) && is_array($week['add'] ?? null) ? $week['add'] : [];

            if (!is_array($week) || ($add['go'] ?? '') !== '1' || ($add['roundId'] ?? '') !== '') {
                continue;
            }

            return [
                'week' => is_string($week['id'] ?? null) ? strtolower($week['id']) : '',
                'divisionIds' => array_map(strtolower(...), array_values(array_filter(is_array($add['divisionIds'] ?? null) ? $add['divisionIds'] : [], is_string(...)))),
                'place' => is_string($add['place'] ?? null) ? $add['place'] : '',
                'sideId' => is_string($add['sideId'] ?? null) ? strtolower($add['sideId']) : '',
                'makeUp' => ($add['makeUp'] ?? '') === '1',
            ];
        }

        return null;
    }

    /**
     * Back from creating a night: the week it was meant for opens its "Add a night" with what was chosen there
     * (organizer_edit_form_controller.js `carry`)
     *
     * @return null|array{week: string, divisionIds: list<string>, place: string, sideId: string, makeUp: bool}
     */
    private static function addFromAddress(Request $request): null|array
    {
        // Typed by hand, a parameter may be a list: read without getString(), which would answer 400
        $query = $request->query->all();
        $text = static fn (string $name): string => is_string($query[$name] ?? null) ? $query[$name] : '';

        if ($text('add') === '') {
            return null;
        }

        return [
            'week' => strtolower($text('add')),
            'divisionIds' => array_map(strtolower(...), array_values(array_filter(is_array($query['add_divisions'] ?? null) ? $query['add_divisions'] : [], is_string(...)))),
            'place' => mb_substr($text('add_place'), 0, LeagueWeekRound::PLACE_MAX_LENGTH),
            'sideId' => strtolower($text('add_side')),
            'makeUp' => $text('add_make_up') === '1',
        ];
    }

    /**
     * The places that get a new name: the old place's key => the new name
     *
     * @param array<string, array{name: string, places: array<string, string>}> $places as they were
     *
     * @return array<string, string>
     */
    private static function changedPlaces(Request $request, array $places): array
    {
        $changed = [];

        foreach (self::renamesOf($request) as $key => $to) {
            [$eventId, $from] = explode('|', $key, 2);

            if (($places[$eventId]['places'][$from] ?? $to) !== $to) {
                $changed[$from] = $to;
            }
        }

        return $changed;
    }

    /**
     * @param list<LeagueWeek> $weeks
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return list<array{id: string, name: string, startsOn: string, counts: bool, rounds: list<array{roundId: string, divisionId: null|string, makeUp: bool, place: string, sideId: null|string}>}>
     */
    private static function rowsOf(array $weeks, array $weekRounds): array
    {
        $roundsByWeek = [];

        foreach ($weekRounds as $weekRound) {
            $roundsByWeek[$weekRound->week->id->toString()][] = [
                'roundId' => $weekRound->round->id->toString(),
                'divisionId' => $weekRound->leagueDivision?->id->toString(),
                'makeUp' => $weekRound->makeUp,
                'place' => $weekRound->place ?? '',
                'sideId' => $weekRound->leagueGroup?->id->toString(),
            ];
        }

        return array_map(static fn (LeagueWeek $week): array => [
            'id' => $week->id->toString(),
            'name' => $week->name ?? '',
            'startsOn' => $week->startsOn?->format('Y-m-d') ?? '',
            'counts' => $week->counts,
            'rounds' => $roundsByWeek[$week->id->toString()] ?? [],
        ], $weeks);
    }

    /**
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return array<string, string> round id => its event
     */
    private static function eventOfRounds(array $weekRounds): array
    {
        $events = [];

        foreach ($weekRounds as $weekRound) {
            $events[$weekRound->round->id->toString()] = $weekRound->round->competition->id->toString();
        }

        return $events;
    }

    /**
     * Each event's places as its nights name them (the "Places" rename list, a night's choice)
     *
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return array<string, array{name: string, places: array<string, string>}> event id => its name and places (key => name)
     */
    private static function placesOf(array $weekRounds): array
    {
        $places = [];

        foreach ($weekRounds as $weekRound) {
            if ($weekRound->place === null) {
                continue;
            }

            $eventId = $weekRound->round->competition->id->toString();
            $places[$eventId]['name'] = $weekRound->round->competition->name;
            $places[$eventId]['places'][LeaguePlaceName::key($weekRound->place)] ??= $weekRound->place;
        }

        return $places;
    }

    /**
     * "Places": a place renamed for every night of it at once (`rename[n]` = event, the place's key, the new name) - a
     * place is never split by renaming one night of it.
     *
     * @param list<LeagueWeekSetting> $settings
     * @param array<string, string> $eventOfRound
     *
     * @return list<LeagueWeekSetting>
     */
    private static function renamed(array $settings, Request $request, array $eventOfRound): array
    {
        $renames = self::renamesOf($request);

        if ($renames === []) {
            return $settings;
        }

        return array_map(static fn (LeagueWeekSetting $week): LeagueWeekSetting => new LeagueWeekSetting(
            id: $week->id,
            name: $week->name,
            startsOn: $week->startsOn,
            counts: $week->counts,
            rounds: array_map(static function (LeagueWeekRoundSetting $round) use ($renames, $eventOfRound): LeagueWeekRoundSetting {
                $key = ($eventOfRound[strtolower($round->roundId)] ?? '') . '|' . LeaguePlaceName::key($round->place);

                return $round->placeName() !== null && isset($renames[$key])
                    ? new LeagueWeekRoundSetting($round->roundId, $round->leagueDivisionId, $round->makeUp, place: $renames[$key], sideId: $round->sideId)
                    : $round;
            }, $week->rounds),
        ), $settings);
    }

    /**
     * The posted weeks as the page's rows again (a refused save keeps what was typed).
     *
     * @param list<LeagueWeekSetting> $settings
     *
     * @return list<array{id: string, name: string, startsOn: string, counts: bool, rounds: list<array{roundId: string, divisionId: null|string, makeUp: bool, place: string, sideId: null|string}>}>
     */
    private static function rowsOfSettings(array $settings): array
    {
        return array_map(static fn (LeagueWeekSetting $week): array => [
            'id' => $week->id ?? '',
            'name' => $week->name ?? '',
            'startsOn' => $week->startsOn?->format('Y-m-d') ?? '',
            'counts' => $week->counts,
            'rounds' => array_map(static fn (LeagueWeekRoundSetting $round): array => [
                'roundId' => $round->roundId,
                'divisionId' => $round->leagueDivisionId,
                'makeUp' => $round->makeUp,
                'place' => $round->place ?? '',
                'sideId' => $round->sideId,
            ], $week->rounds),
        ], $settings);
    }

    /**
     * The weeks as posted (in their order; a week ticked "remove" and an untouched new row left out), each with its
     * kept nights and the night added to it ("all" divisions = one per division).
     *
     * @param list<string> $divisionIds
     *
     * @return list<LeagueWeekSetting>
     */
    private static function submitted(Request $request, array $divisionIds): array
    {
        $weeks = [];
        $all = array_filter($request->request->all('weeks'), is_array(...));
        $posted = array_filter($all, static fn (array $week): bool => ($week['remove'] ?? '') !== '1');
        $moved = [];
        $movedAway = [];

        // A night moved to another week (`week` = that week's index) goes there, also out of a week removed in the same
        // save; one moved to the removed week stays where it was
        foreach ($all as $index => $week) {
            foreach (is_array($week['rounds'] ?? null) ? $week['rounds'] : [] as $key => $round) {
                $target = is_array($round) && is_string($round['week'] ?? null) ? $round['week'] : '';

                if ($target !== '' && $target !== (string) $index && isset($posted[$target])) {
                    $moved[$target][] = $round;
                    $movedAway[$index][$key] = true;
                }
            }
        }

        foreach ($posted as $index => $week) {
            $id = is_string($week['id'] ?? null) && $week['id'] !== '' ? $week['id'] : null;
            $name = is_string($week['name'] ?? null) ? trim($week['name']) : '';
            $startsOnText = is_string($week['startsOn'] ?? null) ? trim($week['startsOn']) : '';
            $startsOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsOnText) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $startsOnText) : false;
            $rounds = [];

            $kept = array_diff_key(is_array($week['rounds'] ?? null) ? $week['rounds'] : [], $movedAway[$index] ?? []);

            foreach ([...$kept, ...$moved[$index] ?? []] as $round) {
                if (!is_array($round) || ($round['remove'] ?? '') === '1' || !is_string($round['roundId'] ?? null) || $round['roundId'] === '') {
                    continue;
                }

                foreach (self::divisionsOfNight($round) as $division) {
                    $rounds[] = new LeagueWeekRoundSetting(
                        $round['roundId'],
                        $division,
                        ($round['makeUp'] ?? '') === '1',
                        place: is_string($round['place'] ?? null) ? $round['place'] : null,
                        sideId: is_string($round['sideId'] ?? null) && $round['sideId'] !== '' ? $round['sideId'] : null,
                    );
                }
            }

            $add = is_array($week['add'] ?? null) ? $week['add'] : [];
            $addRoundId = is_string($add['roundId'] ?? null) ? $add['roundId'] : '';

            if ($addRoundId !== '') {
                $makeUp = ($add['makeUp'] ?? '') === '1';
                $addDivisions = ($add['divisionId'] ?? '') === self::ALL_DIVISIONS && $divisionIds !== [] ? $divisionIds : self::divisionsOfNight($add);
                $addPlace = is_string($add['place'] ?? null) ? $add['place'] : null;
                $addSide = is_string($add['sideId'] ?? null) && $add['sideId'] !== '' ? $add['sideId'] : null;

                foreach ($addDivisions as $divisionId) {
                    $rounds[] = new LeagueWeekRoundSetting($addRoundId, $divisionId, $makeUp, place: $addPlace, sideId: $addSide);
                }
            }

            // An empty new row is no week
            if ($id === null && $name === '' && $startsOn === false && $rounds === [] && ($week['create'] ?? '') !== '1') {
                continue;
            }

            $position = is_numeric($week['position'] ?? null) ? (int) $week['position'] : ((int) $index) + 1;
            $weeks[] = [$position, (int) $index, new LeagueWeekSetting(
                id: $id,
                name: $name !== '' ? $name : null,
                startsOn: $startsOn !== false ? $startsOn : null,
                counts: ($week['counts'] ?? '') === '1',
                rounds: $rounds,
            )];
        }

        usort($weeks, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $week): LeagueWeekSetting => $week[2], $weeks);
    }

    /**
     * The divisions a night is for: the ticked ones (`divisionIds` - a night shared by several is one row of the page), or
     * the one `divisionId` of a row per division. None ticked = none, which a league with divisions refuses.
     *
     * @param array<mixed> $round
     *
     * @return non-empty-list<null|string>
     */
    private static function divisionsOfNight(array $round): array
    {
        if (is_array($round['divisionIds'] ?? null)) {
            $ticked = array_values(array_unique(array_filter($round['divisionIds'], static fn (mixed $id): bool => is_string($id) && $id !== '')));

            return $ticked === [] ? [null] : $ticked;
        }

        return [is_string($round['divisionId'] ?? null) && $round['divisionId'] !== '' ? $round['divisionId'] : null];
    }

    /**
     * The posted "Places" renames: event id (lower case) + '|' + the place's key => the new name
     *
     * @return array<string, string>
     */
    private static function renamesOf(Request $request): array
    {
        $renames = [];

        foreach ($request->request->all('rename') as $rename) {
            if (!is_array($rename) || !is_string($rename['event'] ?? null) || !is_string($rename['from'] ?? null) || !is_string($rename['to'] ?? null)) {
                continue;
            }

            $to = LeaguePlaceName::normalize($rename['to']);

            // Left empty: the place keeps its name
            if ($to !== null) {
                $renames[strtolower($rename['event']) . '|' . $rename['from']] = $to;
            }
        }

        return $renames;
    }

    /**
     * A renamed place in the titles of its nights: a title segment (" - " between them, as the wizard names nights)
     * that is exactly the old place becomes the new one - nothing else of the title changes. Only nights of events the
     * organiser may edit; only the name (EditCompetitionRound keeps every other field as the round has it).
     *
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return list<EditCompetitionRound>
     */
    private function nightTitleRenames(Request $request, array $weekRounds): array
    {
        $renames = self::renamesOf($request);
        $messages = [];

        foreach ($weekRounds as $weekRound) {
            $round = $weekRound->round;
            $eventId = $round->competition->id->toString();
            $from = LeaguePlaceName::key($weekRound->place);
            $to = $renames[strtolower($eventId) . '|' . $from] ?? null;

            if ($from === '' || $to === null || isset($messages[$round->id->toString()]) || !$this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $eventId)) {
                continue;
            }

            $segments = explode(' - ', $round->name);
            $title = implode(' - ', array_map(static fn (string $segment): string => LeaguePlaceName::key($segment) === $from ? $to : $segment, $segments));

            if ($title === $round->name || mb_strlen($title) > self::ROUND_NAME_MAX_LENGTH) {
                continue;
            }

            $messages[$round->id->toString()] = new EditCompetitionRound(
                roundId: $round->id->toString(),
                competitionId: $eventId,
                name: $title,
                // Kept as the round has it (keepFields) - only the name is written
                minutesLimit: $round->minutesLimit ?? 0,
                startsAt: $round->startsAt,
                timezone: $round->timezone ?? $round->displayTimezone(),
                badgeBackgroundColor: $round->badgeBackgroundColor,
                badgeTextColor: $round->badgeTextColor,
                category: $round->category,
                resultsLink: $round->resultsLink,
                keepFields: array_values(array_diff(EditCompetitionRound::FIELDS, ['name'])),
            );
        }

        return array_values($messages);
    }
}
