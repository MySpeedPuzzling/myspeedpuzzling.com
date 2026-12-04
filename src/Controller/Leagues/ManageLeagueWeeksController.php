<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\LeagueWeeksChanged;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueCandidateRounds;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueRounds;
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
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueWeeksController extends AbstractController
{
    public const string ALL_DIVISIONS = 'all';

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
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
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
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        $league = $this->leagueRepository->get($leagueId);
        $weeks = $this->leagueWeekRepository->ofLeague($league);
        $weekRounds = $this->leagueWeekRoundRepository->ofLeague($league);
        $divisions = $this->leagueDivisionRepository->ofLeague($league);
        $version = LeagueWeeksVersion::of(LeagueWeeksVersion::settingsOf($weeks, $weekRounds));
        $rows = self::rowsOf($weeks, $weekRounds);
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

            try {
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

                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_manage.weeks.saved'));

                return $this->redirectToRoute('league_weeks', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueWeeksChanged) {
                // Somebody saved the weeks meanwhile - the page shows what is saved now
                $error = $this->translator->trans('league_manage.weeks.changed_meanwhile');
                $status = Response::HTTP_CONFLICT;
            } catch (LeagueRoundRefused $refused) {
                $error = $this->translator->trans('league_manage.weeks.round_refused.' . $refused->reason);
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                // What the organiser typed stays on the page; only a 409 shows what is saved now
                $rows = self::rowsOfSettings($settings);
            } catch (LeagueInputRefused $refused) {
                $error = $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => match ($refused->field) {
                    'weeks' => League::MAX_WEEKS,
                    'place' => LeagueWeekRound::PLACE_MAX_LENGTH,
                    default => League::MAX_WEEK_ROUNDS,
                }]);
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                // What the organiser typed stays on the page; only a 409 shows what is saved now
                $rows = self::rowsOfSettings($settings);
            } catch (LeagueAccessDenied) {
                $error = $this->translator->trans('league_manage.weeks.round_not_yours');
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                // What the organiser typed stays on the page; only a 409 shows what is saved now
                $rows = self::rowsOfSettings($settings);
            }
        }

        $candidates = $this->leagueCandidateRounds->of($league, $playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS));
        $labels = [];
        $puzzles = [];
        $events = [];

        foreach ($candidates as $candidate) {
            $labels[$candidate->roundId] = $candidate->competitionName . ' – ' . $candidate->roundName . ' (' . $candidate->localDay()->format('Y-m-d') . ')';
            $puzzles[$candidate->roundId] = array_column($candidate->puzzles, 'name');
            $events[$candidate->competitionId] = $candidate->competitionName;
        }

        foreach ($weekRounds as $weekRound) {
            $labels[$weekRound->round->id->toString()] ??= $weekRound->round->competition->name . ' – ' . $weekRound->round->name . ' (' . LeagueRounds::localDay($weekRound->round)->format('Y-m-d') . ')';
        }

        $response = $this->render('league_manage/weeks.html.twig', [
            'league' => $league,
            'rows' => $rows,
            'divisions' => $divisions,
            'sides' => $this->leagueGroupRepository->ofLeague($league),
            'event_of_round' => self::eventOfRounds($weekRounds),
            'places' => self::placesOf($weekRounds),
            'candidates' => $candidates,
            'labels' => $labels,
            'puzzles' => $puzzles,
            'events' => $events,
            'version' => $version,
            'error' => $error,
        ], new Response(status: $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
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

        foreach ($request->request->all('weeks') as $index => $week) {
            if (!is_array($week) || ($week['remove'] ?? '') === '1') {
                continue;
            }

            $id = is_string($week['id'] ?? null) && $week['id'] !== '' ? $week['id'] : null;
            $name = is_string($week['name'] ?? null) ? trim($week['name']) : '';
            $startsOnText = is_string($week['startsOn'] ?? null) ? trim($week['startsOn']) : '';
            $startsOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsOnText) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $startsOnText) : false;
            $rounds = [];

            foreach (is_array($week['rounds'] ?? null) ? $week['rounds'] : [] as $round) {
                if (!is_array($round) || ($round['remove'] ?? '') === '1' || !is_string($round['roundId'] ?? null) || $round['roundId'] === '') {
                    continue;
                }

                $division = is_string($round['divisionId'] ?? null) && $round['divisionId'] !== '' ? $round['divisionId'] : null;
                $rounds[] = new LeagueWeekRoundSetting(
                    $round['roundId'],
                    $division,
                    ($round['makeUp'] ?? '') === '1',
                    place: is_string($round['place'] ?? null) ? $round['place'] : null,
                    sideId: is_string($round['sideId'] ?? null) && $round['sideId'] !== '' ? $round['sideId'] : null,
                );
            }

            $add = is_array($week['add'] ?? null) ? $week['add'] : [];
            $addRoundId = is_string($add['roundId'] ?? null) ? $add['roundId'] : '';

            if ($addRoundId !== '') {
                $division = is_string($add['divisionId'] ?? null) ? $add['divisionId'] : '';
                $makeUp = ($add['makeUp'] ?? '') === '1';
                $addDivisions = $division === self::ALL_DIVISIONS ? $divisionIds : [$division !== '' ? $division : null];
                $addPlace = is_string($add['place'] ?? null) ? $add['place'] : null;
                $addSide = is_string($add['sideId'] ?? null) && $add['sideId'] !== '' ? $add['sideId'] : null;

                foreach ($addDivisions === [] ? [null] : $addDivisions as $divisionId) {
                    $rounds[] = new LeagueWeekRoundSetting($addRoundId, $divisionId, $makeUp, place: $addPlace, sideId: $addSide);
                }
            }

            // An empty new row is no week
            if ($id === null && $name === '' && $startsOn === false && $rounds === []) {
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
