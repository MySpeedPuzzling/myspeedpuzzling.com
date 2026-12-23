<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Services\Leagues\LeagueKindGuard;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Role x route for a league's managers (docs/features/leagues/managers.md). The routes come from the router, so a new one
 * is refused to a manager until somebody decides otherwise HERE:
 * - every route of a league and every route that enters a round's results is classified below and tried by every role;
 * - every other route about an event, a round or a league answers a manager exactly as it answers the same player without
 *   the league - whatever it is, managing the league gives nothing there;
 * - a controller asking for a manager's right without standing in the list fails too, even where a request stops earlier.
 *
 * Every CSRF token is valid here: a refusal is always about rights. What a request wrote is rolled back after it.
 */
final class LeagueManagerRightsMatrixTest extends WebTestCase
{
    private const string LEAGUE = LeagueFixture::LEAGUE_PAIRS;
    private const string OTHER_LEAGUE = '018d0060-0000-0000-0000-0000000009a1';

    // Everything about the league but what is its home's (HOME_TEAM_ROUTES)
    private const array MANAGER_ROUTES = [
        'league_add_rounds',
        'league_confirm_players',
        'league_divisions_groups',
        'league_entry_link',
        'league_link_participant',
        'league_link_partners',
        'league_manage',
        'league_night_results',
        'league_publish',
        'league_puzzle_plan',
        'league_puzzle_plan_make',
        'league_puzzle_plan_nights',
        'league_puzzle_plan_place',
        'league_puzzle_plan_print',
        'league_puzzle_plan_sets',
        'league_puzzle_plan_visibility',
        'league_puzzles',
        'league_settings',
        'league_team_edit',
        'league_team_merge',
        'league_team_remove',
        'league_team_restore',
        'league_teams',
        'league_teams_from_entries',
        'league_unlink',
        'league_weeks',
    ];

    // Who manages it, and what writes into the home's events: the upload (people), the wizard (events and rounds)
    private const array HOME_TEAM_ROUTES = [
        'league_manager_remove',
        'league_managers_add',
        'league_roster_choices',
        'league_roster_confirm',
        'league_roster_discard',
        'league_roster_import',
        'league_roster_preview',
        'league_wizard_continue',
        'league_wizard_done',
        'league_wizard_places',
        'league_wizard_puzzles',
        'league_wizard_review',
        'league_wizard_scoring',
        'league_wizard_teams',
    ];

    private const array HOME_OWNER_ROUTES = ['league_delete'];

    // Entering the results of one round: the event's organisers and referees, and the managers of a league it is in
    private const array ROUND_RESULTS_ROUTES = [
        'live_results',
        'official_results_event_people',
        'official_results_record',
        'official_results_round_state',
    ];

    // A ranking's address of a season sends its people to the season's own page (LeagueKindRouteListener)
    private const array LEADS_TO_THE_LEAGUE = ['ranking_manage', 'ranking_settings'];

    // Whoever may edit the event as well: without that they refuse a manager, by the event's own right
    private const array NEEDS_THE_EVENT_TOO = ['league_add_rounds'];

    // Open, and nothing there: every id of the test is real, but the entry to link is a field nobody filled in
    private const array NOTHING_THERE = ['league_entry_link'];

    private const string MANAGER = PlayerFixture::PLAYER_REGULAR;
    private const string REFEREE = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;

    /** @var array<string, string> */
    private array $nothingThere = [];
    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);
        $everyTokenIsValid = new class () implements CsrfTokenManagerInterface {
            public function getToken(string $tokenId): CsrfToken
            {
                return new CsrfToken($tokenId, 'valid');
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                return $this->getToken($tokenId);
            }

            public function removeToken(string $tokenId): null|string
            {
                return null;
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                return true;
            }
        };
        $container->set('security.csrf.token_manager', $everyTokenIsValid);

        // Every place of the league is kept: these are only added
        $this->database->insert('competition_referee', ['id' => Uuid::uuid7()->toString(), 'competition_id' => LeagueFixture::VENUE_A, 'player_id' => self::REFEREE, 'added_at' => '2026-01-01 10:00:00']);
        $container->get(MessageBusInterface::class)->dispatch(new AddLeagueManager(self::LEAGUE, self::MANAGER, self::OWNER));
        // As between two requests: the rights read before the person was added are of the request that added them
        $container->get('services_resetter')->reset();
    }

    public function testEveryRouteOfALeagueIsDecided(): void
    {
        $decided = [...self::MANAGER_ROUTES, ...self::HOME_TEAM_ROUTES, ...self::HOME_OWNER_ROUTES];
        $ofLeagues = array_filter(array_keys(LeagueKindGuard::SEASON_ROUTES), static fn (string $route): bool => str_starts_with($route, 'speedpuzzling_web_internalapi_') === false);
        $undecided = array_values(array_diff([...$ofLeagues, 'league_publish', 'league_delete'], $decided));

        self::assertSame([], $undecided, 'Decide who may open these routes of a league: a manager (MANAGER_ROUTES) or its home\'s team only.');
        self::assertCount(count($decided), array_unique($decided));
    }

    public function testNoControllerAsksForAManagersRightUnlisted(): void
    {
        $listed = [...self::MANAGER_ROUTES, ...self::ROUND_RESULTS_ROUTES, 'league_detail'];
        $asking = [];

        foreach ($this->routes() as $name => $route) {
            $class = explode('::', self::text($route->getDefault('_controller')))[0];
            $file = class_exists($class) ? new \ReflectionClass($class)->getFileName() : false;
            $source = $file !== false ? (string) file_get_contents($file) : '';

            if (preg_match('/LEAGUE_MANAGE|ROUND_RESULTS_ENTRY|LeagueRoundRights|LeaguePuzzlePlanPages/', $source) === 1) {
                $asking[] = $name;
            }
        }

        sort($asking);
        sort($listed);
        self::assertSame($listed, $asking);
    }

    /**
     * @return iterable<string, array{0: null|string, 1: list<string>, 2: list<string>, 3?: bool}> who => player, league routes open, round routes open, added to the home's team
     */
    public static function roles(): iterable
    {
        $manager = array_values(array_diff(self::MANAGER_ROUTES, self::NEEDS_THE_EVENT_TOO));

        yield 'nobody signed in' => [null, [], []];
        yield 'another player' => [PlayerFixture::PLAYER_PRIVATE, [], []];
        yield 'a referee of the event' => [self::REFEREE, [], self::ROUND_RESULTS_ROUTES];
        yield 'a manager' => [self::MANAGER, $manager, self::ROUND_RESULTS_ROUTES];
        yield 'a co-editor of the home' => [PlayerFixture::PLAYER_PRIVATE, [...self::MANAGER_ROUTES, ...self::HOME_TEAM_ROUTES], self::ROUND_RESULTS_ROUTES, true];
        yield 'the owner of the home' => [self::OWNER, [...self::MANAGER_ROUTES, ...self::HOME_TEAM_ROUTES, ...self::HOME_OWNER_ROUTES], self::ROUND_RESULTS_ROUTES];
        yield 'an admin' => [PlayerFixture::PLAYER_ADMIN, [...self::MANAGER_ROUTES, ...self::HOME_TEAM_ROUTES, ...self::HOME_OWNER_ROUTES], self::ROUND_RESULTS_ROUTES];
    }

    /**
     * @param list<string> $leagueRoutes
     * @param list<string> $roundRoutes
     */
    #[DataProvider('roles')]
    public function testWhoOpensWhatOfALeague(null|string $playerId, array $leagueRoutes, array $roundRoutes, bool $joinsTheTeam = false): void
    {
        if ($joinsTheTeam) {
            $this->database->insert('competition_series_maintainer', ['competition_series_id' => LeagueFixture::SERIES_BROOKFIELD, 'player_id' => $playerId]);
        }

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }

        self::assertSame(self::sorted([...$leagueRoutes, ...$roundRoutes]), $this->openRoutes());
        // A 404 is no answer: never "open" but for the listed ones, which say it to those who may open them
        self::assertSame(self::sorted(array_values(array_intersect(self::NOTHING_THERE, $leagueRoutes))), self::sorted(array_values($this->nothingThere)));
    }

    /**
     * A manager loses the right with the person or the round, at once - and one of ANOTHER league with a round of the same
     * event opens that round only.
     */
    public function testARightEndsWithThePersonAndWithTheRound(): void
    {
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        // The league itself, and what is about one night of it
        $tried = [...self::ROUND_RESULTS_ROUTES, 'league_night_results', 'league_weeks'];
        self::assertSame(self::sorted($tried), $this->openRoutes($tried));

        // The night taken out of the league: the league stays theirs, the night's results do not
        $this->database->beginTransaction();
        $this->database->executeStatement('DELETE FROM league_week_round WHERE round_id = :round', ['round' => self::round()]);
        self::assertSame(['league_weeks'], $this->openRoutes($tried));
        $this->database->rollBack();

        // The event moved out of the league's home: its organisers alone enter its results
        $this->database->beginTransaction();
        $this->database->executeStatement('UPDATE competition SET series_id = NULL WHERE id = :id', ['id' => LeagueFixture::VENUE_A]);
        self::assertSame(['league_weeks'], $this->openRoutes($tried));
        $this->database->rollBack();

        // A manager of another league that holds a different round of the same event
        $this->database->beginTransaction();
        $this->database->executeStatement('DELETE FROM league_manager');
        $this->otherLeagueWithTheMakeUpNight();
        self::assertSame([], $this->openRoutes($tried));
        self::assertSame(self::sorted(self::ROUND_RESULTS_ROUTES), $this->openRoutes(self::ROUND_RESULTS_ROUTES, LeagueFixture::ROUND_A_MAKE_UP_3));
        $this->database->rollBack();

        // Removed from the league
        $this->database->executeStatement('DELETE FROM league_manager');
        self::assertSame([], $this->openRoutes($tried));
    }

    /**
     * Everything else in the router that is about an event, a round or a league: the same answer with and without managing
     * the league, for reading and for writing. The internal API knows no player (a token of its own), so it is left out.
     */
    public function testManagingALeagueGivesNothingElsewhere(): void
    {
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $listed = [...self::MANAGER_ROUTES, ...self::ROUND_RESULTS_ROUTES, ...self::LEADS_TO_THE_LEAGUE];
        $different = [];
        $tried = 0;

        foreach ($this->routes() as $name => $route) {
            if (in_array($name, $listed, true) || str_starts_with($name, 'speedpuzzling_web_internalapi_')) {
                continue;
            }

            foreach (array_intersect($route->getMethods() ?: ['GET', 'POST'], ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $asManager = $this->answer($name, $route, $method);
                $tried++;

                // Refused as it is: nothing to compare
                if (in_array($asManager, [401, 403, 404, 405], true)) {
                    continue;
                }

                $this->database->beginTransaction();
                $this->database->executeStatement('DELETE FROM league_manager');
                $withoutTheLeague = $this->answer($name, $route, $method);
                $this->database->rollBack();

                if ($asManager !== $withoutTheLeague) {
                    $different[] = sprintf('%s %s: %d, without the league %d', $method, $name, $asManager, $withoutTheLeague);
                }
            }
        }

        self::assertSame([], $different);
        self::assertGreaterThan(250, $tried);
    }

    /**
     * @param null|list<string> $names null = every classified route
     *
     * @return list<string> the routes that answer - with a page, a redirect, or a refusal of the (empty) input
     */
    private function openRoutes(null|array $names = null, null|string $roundId = null): array
    {
        $open = [];
        $names ??= [...self::MANAGER_ROUTES, ...self::HOME_TEAM_ROUTES, ...self::HOME_OWNER_ROUTES, ...self::ROUND_RESULTS_ROUTES];

        foreach ($this->routes() as $name => $route) {
            if (in_array($name, $names, true) === false) {
                continue;
            }

            $answers = [];

            foreach (array_intersect($route->getMethods(), ['GET', 'POST']) as $method) {
                $status = $this->answer($name, $route, $method, $roundId);
                self::assertLessThan(500, $status, $method . ' ' . $name);

                if ($status === Response::HTTP_NOT_FOUND) {
                    $this->nothingThere[$name] = $name;
                }

                $answers[] = $this->isRefused($status) === false;
            }

            // Reading and writing are one right
            self::assertCount(1, array_unique($answers), $name);

            if ($answers[0]) {
                $open[] = $name;
            }
        }

        return self::sorted($open);
    }

    private function answer(string $name, Route $route, string $method, null|string $roundId = null): int
    {
        $values = [
            '_locale' => 'en',
            'leagueId' => self::LEAGUE,
            'competitionId' => LeagueFixture::VENUE_A,
            'roundId' => $roundId ?? self::round(),
            'entrantId' => LeagueFixture::ENTRANT_CORNER_CREW,
            'participantId' => LeagueFixture::PARTICIPANT_A_CORNER_1,
            'playerId' => self::MANAGER,
            'token' => str_repeat('a', 32),
        ];
        $url = $route->getPath();

        foreach (self::variables($route) as $variable) {
            $value = $values[$variable] ?? self::text($route->getDefault($variable));
            $requirement = self::text($route->getRequirement($variable));

            if ($value === '' || ($requirement !== '' && preg_match('{^(?:' . $requirement . ')$}', $value) !== 1)) {
                // An id of nothing, else the first choice of the route's list
                $value = array_find(['018d0060-0000-0000-0000-00000000ffff', '1', 'a', str_repeat('a', 32), str_repeat('a', 64), ...explode('|', $requirement)], static fn (string $one): bool => $requirement === '' || preg_match('{^(?:' . $requirement . ')$}', $one) === 1) ?? 'x';
            }

            $url = str_replace(['{' . $variable . '}', '{!' . $variable . '}'], $value, $url);
        }

        if ($name === 'league_add_rounds') {
            $url .= '?competition=' . LeagueFixture::VENUE_A;
        }

        $json = str_contains($name, 'official_results');
        $this->database->beginTransaction();

        try {
            $this->browser->request(
                $method,
                $url,
                $method === 'GET' ? [] : ['_token' => 'valid'],
                server: $json ? ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_CSRF_TOKEN' => str_repeat('a', 32)] : [],
                content: $json ? '{}' : null,
            );
        } finally {
            $this->database->rollBack();
        }

        $response = $this->browser->getResponse();

        // Sent to sign in = refused
        if ($response->isRedirect() && str_contains((string) $response->headers->get('Location'), '/login')) {
            return Response::HTTP_UNAUTHORIZED;
        }

        // SilentFormSubmissionGuard of the tests: a POST without the form's fields is no submit, so the page came
        if ($response->getStatusCode() === 500 && str_contains((string) $response->getContent(), 'was answered with a 200 page')) {
            return Response::HTTP_OK;
        }

        return $response->getStatusCode();
    }

    private function isRefused(int $status): bool
    {
        return in_array($status, [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN], true);
    }

    /**
     * @return array<string, Route> canonical name => the English route, of everything about an event, a round or a league
     */
    private function routes(): array
    {
        $routes = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $locale = $route->getDefault('_locale');

            if ($route->getDefault('_canonical_route') !== null && $locale !== 'en') {
                continue;
            }

            if (array_intersect(self::variables($route), ['leagueId', 'competitionId', 'roundId']) !== []) {
                $routes[self::text($route->getDefault('_canonical_route')) ?: $name] = $route;
            }

            if ($name === 'league_detail' || $route->getDefault('_canonical_route') === 'league_detail') {
                $routes['league_detail'] = $route;
            }
        }

        return $routes;
    }

    /**
     * @return list<string>
     */
    private static function variables(Route $route): array
    {
        return array_values(array_filter($route->compile()->getVariables(), is_string(...)));
    }

    // A Competitive night of the league at venue A (week 5: recorded, not published)
    private static function round(): string
    {
        return LeagueFixture::round('a', 'competitive', 5);
    }

    private function otherLeagueWithTheMakeUpNight(): void
    {
        $this->database->executeStatement("INSERT INTO league (id, name, slug, category, rules, created_at, series_id, kind) SELECT :id, 'Another Pairs League', 'another-pairs-league', category, rules, created_at, series_id, kind FROM league WHERE id = :league", ['id' => self::OTHER_LEAGUE, 'league' => self::LEAGUE]);
        $weekId = Uuid::uuid7()->toString();
        $this->database->insert('league_week', ['id' => $weekId, 'league_id' => self::OTHER_LEAGUE, 'position' => 1, 'counts' => 1]);
        $this->database->insert('league_week_round', ['id' => Uuid::uuid7()->toString(), 'week_id' => $weekId, 'round_id' => LeagueFixture::ROUND_A_MAKE_UP_3]);
        $this->database->insert('league_manager', ['id' => Uuid::uuid7()->toString(), 'league_id' => self::OTHER_LEAGUE, 'player_id' => self::MANAGER, 'added_at' => '2026-01-01 10:00:00']);
    }

    /**
     * @param array<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
