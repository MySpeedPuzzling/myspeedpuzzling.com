<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Query\GetLeagueEventDivisionCounts;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueRoundRights;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\SetLeagueDivisionSettings;
use SpeedPuzzling\Web\Message\SetLeagueEventDivisions;
use SpeedPuzzling\Web\Services\Leagues\LeagueEventDivisionMapping;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's divisions and sides (plan v2 ORG `league_divisions_groups`): two lists on one page, each saved whole
 * (`list` = divisions → SetLeagueDivisions, sides → SetLeagueGroups); an emptied name removes the row. Removing a
 * division that teams or week nights use asks first (LeagueDivisionsInUse → 422 with a confirmation), and the people
 * whose second team link the save removed (one person, one team per division) are named in the flash. Which side a team
 * plays for is set on the teams page; how sides score is a rule on the settings page.
 *
 * Divisions from the event (docs/features/leagues/moving-divisions.md Part 1): a division's short mark (`shortName`), and
 * from two divisions "Can players move between divisions during the season?" (`list=settings` → SetLeagueDivisionSettings;
 * refused while somebody is linked to teams of two divisions - named, with the way to merge them) with the choice of
 * tables; then which league division each event division is (`list=event_divisions` → SetLeagueEventDivisions).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueDivisionsController extends AbstractController
{
    // Empty rows offered for new divisions or sides while there are none - one alone would divide nothing
    private const int FIRST_ROWS = 2;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueDivisionRepository $leagueDivisionRepository,
        private readonly LeagueGroupRepository $leagueGroupRepository,
        private readonly LeagueEntrantRepository $leagueEntrantRepository,
        private readonly LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private readonly LeagueTeamRefusals $leagueTeamRefusals,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly LeagueEventDivisionMapping $leagueEventDivisionMapping,
        private readonly LeagueWords $leagueWords,
        private readonly GetLeagueEventDivisionCounts $getLeagueEventDivisionCounts,
        private readonly LeagueRoundRights $leagueRoundRights,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/divize',
            'en' => '/en/manage-league/{leagueId}/divisions',
            'es' => '/es/manage-league/{leagueId}/divisions',
            'ja' => '/ja/manage-league/{leagueId}/divisions',
            'fr' => '/fr/manage-league/{leagueId}/divisions',
            'de' => '/de/manage-league/{leagueId}/divisions',
        ],
        name: 'league_divisions_groups',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        $league = $this->leagueRepository->get($leagueId);
        $saved = $this->saved($league);
        $lists = array_map(static fn (array $names): array => array_map(static fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names)), $saved);
        $errors = ['divisions' => null, 'sides' => null, 'settings' => null];
        $inUse = null;
        $shortNames = [];

        foreach ($this->leagueDivisionRepository->ofLeague($league) as $division) {
            $shortNames[$division->id->toString()] = $division->shortName;
        }

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-divisions-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $posted = $request->request->getString('list');

            if ($posted === 'settings' || $posted === 'event_divisions') {
                $refused = $posted === 'settings' ? $this->saveSettings($request, $league) : $this->saveEventDivisions($request, $league);

                if ($refused === null) {
                    $this->leagueLiveUpdates->changed($leagueId);
                    $this->addFlash('success', $this->translator->trans('league_manage.divisions.moving.saved'));

                    return $this->redirectToRoute('league_divisions_groups', ['leagueId' => $leagueId, '_fragment' => 'list-moving'], Response::HTTP_SEE_OTHER);
                }

                $errors['settings'] = $refused;
            } else {
                $result = $this->saveList($request, $league, $posted === 'sides' ? 'sides' : 'divisions', $saved, $lists, $errors);

                if ($result instanceof Response) {
                    return $result;
                }

                [$lists, $errors, $inUse] = $result;
            }
        }

        foreach (['divisions' => League::MAX_DIVISIONS, 'sides' => League::MAX_GROUPS] as $list => $max) {
            $typed = array_filter($lists[$list], static fn (array $row): bool => $row['id'] === null) !== [];

            for ($added = $typed ? 1 : 0, $rows = $saved[$list] === [] ? self::FIRST_ROWS : 1; $added < $rows && count($lists[$list]) < $max; $added++) {
                $lists[$list][] = ['id' => null, 'name' => ''];
            }
        }

        $response = $this->render('league_manage/divisions.html.twig', [
            'league' => $league,
            'lists' => $lists,
            'saved' => $saved,
            'counts' => $this->counts($league),
            'kept_by_nights' => $this->keptByNights($league),
            'errors' => $errors,
            'in_use' => $inUse,
            'short_names' => $shortNames,
            'moving' => $this->moving($league),
            'events' => $this->getLeagueEventDivisionCounts->ofLeague($leagueId),
        ], new Response(status: $errors['divisions'] !== null || $errors['sides'] !== null || $errors['settings'] !== null || $inUse !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * A list saved whole (divisions or sides): the answer, or what the page shows again.
     *
     * @param 'divisions'|'sides' $list
     * @param array{divisions: array<string, string>, sides: array<string, string>} $saved
     * @param array{divisions: list<array{id: null|string, name: string, shortName?: false|null|string}>, sides: list<array{id: null|string, name: string, shortName?: false|null|string}>} $lists
     * @param array{divisions: null|string, sides: null|string, settings: null|string} $errors
     *
     * @return Response|array{array{divisions: list<array{id: null|string, name: string, shortName?: false|null|string}>, sides: list<array{id: null|string, name: string, shortName?: false|null|string}>}, array{divisions: null|string, sides: null|string, settings: null|string}, null|LeagueDivisionsInUse}
     */
    private function saveList(Request $request, League $league, string $list, array $saved, array $lists, array $errors): Response|array
    {
        $inUse = null;
        $known = array_fill_keys(array_column($lists[$list], 'id'), true);
        $submitted = self::submitted($request, $known);

        if ($list === 'divisions') {
            $lists['divisions'] = $submitted;
        } else {
            $lists['sides'] = $submitted;
        }

        $items = array_values(array_map(
            static fn (array $row): LeagueNamedItem => new LeagueNamedItem($row['id'], $row['name'], $list === 'divisions' && $row['shortName'] !== false ? $row['shortName'] : false),
            array_filter($submitted, static fn (array $row): bool => trim($row['name']) !== ''),
        ));

        $eventOfNight = $this->eventOfNight($league);

        try {
            if ($list === 'divisions') {
                $envelope = $this->messageBus->dispatch(new SetLeagueDivisions($league->id->toString(), $items, $this->retrieveLoggedUserProfile->getProfile()?->playerId, $request->request->getBoolean('confirm_clearing')));
                /** @var list<string> $unlinked */
                $unlinked = $envelope->last(HandledStamp::class)?->getResult() ?? [];
            } else {
                $this->messageBus->dispatch(new SetLeagueGroups($league->id->toString(), $items));
                $unlinked = [];
            }

            $this->leagueLiveUpdates->changed($league->id->toString());
            [$message, $landing] = $this->changed($list, $saved[$list], $this->saved($league)[$list]);
            $nightsOut = $list === 'divisions' && $saved['divisions'] === [] ? array_diff_key($eventOfNight, $this->eventOfNight($league)) : [];

            if ($nightsOut !== []) {
                // The first division took the nights out of the weeks: the way back is the next thing to do
                $events = array_values(array_unique($nightsOut));
                $this->addFlash(ManageLeagueWeeksController::NOTICE_FLASH, [
                    'tone' => 'attention',
                    'title' => $message,
                    'text' => $this->leagueWords->trans('league_manage.divisions.nights_out', $league->rules()->seasonWord, ['%count%' => count($nightsOut)]),
                    'url' => count($events) === 1
                        ? $this->generateUrl('league_add_rounds', ['leagueId' => $league->id->toString(), 'competition' => $events[0]])
                        : $this->generateUrl('league_weeks', ['leagueId' => $league->id->toString()]),
                    'link' => $this->leagueWords->trans('league_manage.put_nights_back', $league->rules()->seasonWord),
                ]);
            } else {
                $this->addFlash('success', $message);
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, $landing);
            }

            if ($unlinked !== []) {
                $this->addFlash('warning', $this->translator->trans('league_manage.divisions.unlinked', [
                    '%count%' => count($unlinked),
                    '%names%' => $this->leagueTeamRefusals->names($unlinked, $league->id->toString()),
                ]));
            }

            return $this->redirectToRoute('league_divisions_groups', ['leagueId' => $league->id->toString()], Response::HTTP_SEE_OTHER);
        } catch (LeagueInputRefused $refused) {
            $errors[$list] = $this->translator->trans('league_manage.errors.' . $refused->reason . ($refused->reason === LeagueInputRefused::DUPLICATE ? '_' . $list : ''), ['%max%' => $list === 'divisions' ? League::MAX_DIVISIONS : League::MAX_GROUPS, '%home%' => $league->homeName()]);
        } catch (LeagueDivisionsInUse $refused) {
            $inUse = $refused;
        }

        return [$lists, $errors, $inUse];
    }

    /**
     * @return array{divisions: array<string, string>, sides: array<string, string>} id => name, in their order
     */
    private function saved(League $league): array
    {
        $saved = ['divisions' => [], 'sides' => []];

        foreach ($this->leagueDivisionRepository->ofLeague($league) as $division) {
            $saved['divisions'][$division->id->toString()] = $division->name;
        }

        foreach ($this->leagueGroupRepository->ofLeague($league) as $side) {
            $saved['sides'][$side->id->toString()] = $side->name;
        }

        return $saved;
    }

    /**
     * @return array<string, string> round id of a night in a week => its event's id
     */
    private function eventOfNight(League $league): array
    {
        $events = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $events[$weekRound->round->id->toString()] = $weekRound->round->competition->id->toString();
        }

        return $events;
    }

    /**
     * @return array<string, array{teams: int, nights: int}> id of a division or side => what uses it
     */
    private function counts(League $league): array
    {
        $teams = [];
        $nights = [];

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
            foreach ($entrant->isRemoved() ? [] : array_filter([$entrant->division, $entrant->group]) as $item) {
                $teams[$item->id->toString()] = ($teams[$item->id->toString()] ?? 0) + 1;
            }
        }

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            foreach (array_filter([$weekRound->leagueDivision, $weekRound->leagueGroup]) as $item) {
                $nights[$item->id->toString()][$weekRound->round->id->toString()] = true;
            }
        }

        $counts = [];

        foreach (array_keys($teams + $nights) as $id) {
            $counts[$id] = ['teams' => $teams[$id] ?? 0, 'nights' => count($nights[$id] ?? [])];
        }

        return $counts;
    }

    /**
     * What a league's manager may not do here, as nights would leave the league that they could not put back: add its first
     * division (`first`), or remove a division (by its id) - SetLeagueDivisions refuses the same.
     *
     * @return array<string, true>
     */
    private function keptByNights(League $league): array
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $divisionsOfNight = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            if ($this->leagueRoundRights->isOnlyManagerFor($playerId, $league, $weekRound->round->competition->id->toString())) {
                $divisionsOfNight[$weekRound->round->id->toString()][$weekRound->leagueDivision?->id->toString() ?? 'first'] = true;
            }
        }

        // A night another division plays too stays in the league without this one
        return array_merge(...array_values(array_filter($divisionsOfNight, static fn (array $divisions): bool => count($divisions) === 1)));
    }

    /**
     * What a save did, in words, and where the page lands
     *
     * @param array<string, string> $before id => name
     * @param array<string, string> $after
     *
     * @return array{string, string}
     */
    private function changed(string $list, array $before, array $after): array
    {
        $changes = [];

        foreach (array_diff_key($after, $before) as $id => $name) {
            $changes[] = ['added', $name, 'item-' . $id];
        }

        foreach (array_diff_key($before, $after) as $name) {
            $changes[] = ['removed', $name, 'list-' . $list];
        }

        foreach (array_intersect_key($after, $before) as $id => $name) {
            if ($name !== $before[$id]) {
                $changes[] = ['renamed', $name, 'item-' . $id];
            }
        }

        return count($changes) === 1
            ? [$this->translator->trans('league_manage.divisions.done.' . $changes[0][0], ['%name%' => $changes[0][1]]), $changes[0][2]]
            : [$this->translator->trans('league_manage.divisions.saved_' . $list), $changes[0][2] ?? 'list-' . $list];
    }

    /**
     * The posted rows in their order; an id is kept only for one of the league's own.
     *
     * @param array<string, true> $known
     *
     * @return list<array{id: null|string, name: string, shortName: false|string}>
     */
    private static function submitted(Request $request, array $known): array
    {
        $rows = [];

        foreach ($request->request->all('items') as $row) {
            if (!is_array($row)) {
                continue;
            }

            $id = is_string($row['id'] ?? null) ? strtolower($row['id']) : '';
            $rows[] = [
                'id' => isset($known[$id]) ? $id : null,
                'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
                // Only rows with the field change their mark
                'shortName' => is_string($row['shortName'] ?? null) ? $row['shortName'] : false,
            ];
        }

        return $rows;
    }

    /**
     * "Can players move between divisions during the season?" - null when saved, else why not.
     */
    private function saveSettings(Request $request, League $league): null|string
    {
        $from = LeagueDivisionsFrom::tryFrom($request->request->getString('divisionsFrom')) ?? LeagueDivisionsFrom::Team;
        $tables = LeagueDivisionTables::tryFrom($request->request->getString('divisionTables')) ?? $league->rules()->divisionTables;

        try {
            $this->messageBus->dispatch(new SetLeagueDivisionSettings($league->id->toString(), $from, $tables));
        } catch (LeagueLinkRefused $refused) {
            return $this->translator->trans('league_manage.divisions.moving.teams_in_several', [
                '%count%' => count($refused->participantIds),
                '%names%' => $this->leagueTeamRefusals->names($refused->participantIds, $league->id->toString()),
            ]);
        }

        return null;
    }

    /**
     * Which league division each event division is - null when saved, else why not.
     */
    private function saveEventDivisions(Request $request, League $league): null|string
    {
        $known = array_fill_keys(array_column($this->leagueEventDivisionMapping->listed($league), 'eventDivisionId'), true);
        $divisions = [];

        foreach ($request->request->all('eventDivisions') as $eventDivisionId => $leagueDivisionId) {
            if (isset($known[(string) $eventDivisionId]) && is_string($leagueDivisionId)) {
                $divisions[(string) $eventDivisionId] = $leagueDivisionId !== '' ? $leagueDivisionId : null;
            }
        }

        try {
            $this->messageBus->dispatch(new SetLeagueEventDivisions($league->id->toString(), $divisions));
        } catch (LeagueInputRefused $refused) {
            return $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => League::MAX_DIVISIONS]);
        }

        return null;
    }

    /**
     * What the "Moving between divisions" card shows: the settings, the events' divisions by event.
     *
     * @return array{fromEvent: bool, tables: string, events: list<array{id: string, name: string, divisions: list<array{id: string, name: string, shortName: null|string, leagueDivisionId: null|string}>}>}
     */
    private function moving(League $league): array
    {
        $events = [];

        foreach ($this->leagueEventDivisionMapping->listed($league) as $row) {
            $events[$row['competitionId']]['id'] = $row['competitionId'];
            $events[$row['competitionId']]['name'] = $row['competitionName'];
            $events[$row['competitionId']]['divisions'][] = ['id' => $row['eventDivisionId'], 'name' => $row['name'], 'shortName' => $row['shortName'], 'leagueDivisionId' => $row['leagueDivisionId']];
        }

        return [
            'fromEvent' => $league->divisionsFromEvent(),
            'tables' => $league->rules()->divisionTables->value,
            'events' => array_values($events),
        ];
    }
}
