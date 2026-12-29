<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetLeagueHomeTeams;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeTeam;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueUnlinkedPartner;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueCandidateRounds;
use SpeedPuzzling\Web\Services\Leagues\LeagueNights;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicTablesBuilder;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamsOverview;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's organiser page (plan v2 ORG `league_manage`): the nights that wait for their organiser, what needs a look,
 * the season week by week and its tables as the organiser sees them (LeagueReader::organiserView() - CORE computes every
 * number, this page only shows them). Organiser-only: noindex, never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueController extends AbstractController
{
    public function __construct(
        private readonly LeagueReader $leagueReader,
        private readonly LeagueTeamsOverview $leagueTeamsOverview,
        private readonly LeagueNights $leagueNights,
        private readonly LeagueCandidateRounds $leagueCandidateRounds,
        private readonly LeagueRepository $leagueRepository,
        private readonly TranslatorInterface $translator,
        private readonly LeagueWords $leagueWords,
        private readonly LeaguePublicTablesBuilder $leaguePublicTablesBuilder,
        private readonly GetLeagueHomeTeams $getLeagueHomeTeams,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}',
            'en' => '/en/manage-league/{leagueId}',
            'es' => '/es/manage-league/{leagueId}',
            'ja' => '/ja/manage-league/{leagueId}',
            'fr' => '/fr/manage-league/{leagueId}',
            'de' => '/de/manage-league/{leagueId}',
        ],
        name: 'league_manage',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $view = $this->leagueReader->organiserView($leagueId, $playerId);
        $partners = [];

        // Counted as people, the way the teams page offers them - read only when somebody is not linked
        if (array_any($view->result->warnings, static fn (LeagueWarning $warning): bool => $warning->kind === LeagueWarningKind::PartnerNotLinked)) {
            $partners = array_filter($this->leagueTeamsOverview->of($view, $playerId)->partners, static fn (LeagueUnlinkedPartner $partner): bool => $partner->canBeLinked());
        }

        $nights = $playerId !== null ? $this->leagueNights->of($leagueId, $playerId, $this->shownBeside($view)) : [];

        // Weeks without a single night (the first division takes them out): the nights are still there, so say where
        $inNoWeek = $playerId !== null && $view->weeks !== [] && array_all($view->weeks, static fn (LeagueViewWeek $week): bool => $week->rounds === [])
            ? $this->leagueCandidateRounds->forEmptyWeeks($this->leagueRepository->get($leagueId), $playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), array_column($view->weeks, 'startsOn'))
            : [];
        $eventsInNoWeek = array_values(array_unique(array_column($inNoWeek, 'competitionId')));

        // A league shown in parts (side-tables.md): the tables of the one chosen (`?table=`) - everything else on the page is
        // the whole league's
        $table = $request->query->all()['table'] ?? '';
        $tablesView = $view->parts !== [] ? $this->leagueReader->organiserView($leagueId, $playerId, is_string($table) ? $table : '') : $view;

        $response = $this->render('league_manage/manage.html.twig', [
            'league' => $view,
            'tables_view' => $tablesView,
            // What each table says beyond its numbers (why somebody has no place) - computed from the view, nothing read
            'tables' => $this->leaguePublicTablesBuilder->build($tablesView),
            'nights' => $nights,
            'now' => LeagueNightsNow::of($nights),
            'awards_night' => LeagueNightsNow::awardsNight($nights),
            'partners_to_link' => count($partners),
            'nights_in_no_week' => count($inNoWeek),
            'managed_by' => LeagueHomeTeam::people($this->getLeagueHomeTeams->ofLeague($leagueId, $playerId)),
            'put_back_event' => count($eventsInNoWeek) === 1 ? $eventsInNoWeek[0] : null,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * What the page says next to each night anyway (LeagueNightName)
     *
     * @return array<string, list<string>> round id => texts
     */
    private function shownBeside(LeagueView $view): array
    {
        $names = [...array_column($view->divisions, 'name'), ...array_column($view->groups, 'name')];
        $places = [];

        foreach ($view->weeks as $week) {
            $places = [...$places, ...array_filter(array_column($week->rounds, 'place'), static fn (null|string $place): bool => $place !== null && $place !== '')];
        }

        $shown = [];

        foreach ($view->weeks as $week) {
            foreach ($week->rounds as $round) {
                $shown[$round->roundId] = [
                    ...$shown[$round->roundId] ?? $names,
                    $week->label ?? '',
                    $this->leagueWords->trans('league_manage.week_label', $view->rules->seasonWord, ['%n%' => $week->position]),
                    // Named after another of the league's places: the night has moved, its name has not
                    ...($round->place ?? '') !== '' ? $places : [],
                    ...$round->makeUp ? ['make-up', $this->translator->trans('league_manage.weeks.make_up')] : [],
                ];
            }
        }

        return $shown;
    }
}
