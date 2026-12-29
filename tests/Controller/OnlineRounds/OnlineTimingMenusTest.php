<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * Where an organiser finds online timing (docs/features/online-competitions/, stream C1): "Online timing" in an online
 * event's ⋯ menu (events/_manage_items.html.twig, to the event's Online timing page: its rounds + personal links) and
 * "Online timing settings" + "Online timing" among the round tools of a round that uses it
 * (official_results/_round_tool_links.html.twig) - only for the event's organisers (COMPETITION_EDIT), nothing for any
 * other event or round. Each page has one name wherever it is linked (organizer guide naming pass, 2026-12-12).
 */
final class OnlineTimingMenusTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string ROUND_WITHOUT = '018d0050-0000-0000-0000-0000000001d1';
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testTheMenuOfAnOnlineEventLeadsToOnlineTiming(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/event-actions/competition/' . self::COMPETITION . '?return=' . rawurlencode('/en/events'), server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);

        self::assertResponseIsSuccessful();
        $link = $this->menuLink($crawler, 'Online timing');
        self::assertNotNull($link);
        self::assertSame('/en/online-competitions/' . self::COMPETITION . '/links', parse_url($link, PHP_URL_PATH));
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        self::assertSame('/en/events', $query['return'] ?? null);

        // An in-person event has none
        $crawler = $browser->request('GET', '/en/event-actions/competition/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertNull($this->menuLink($crawler, 'Online timing'));
    }

    public function testAnOrganiserSeesItAndAPlayerWithoutCompetitionEditDoesNot(): void
    {
        $browser = self::createClient();
        $this->connection($browser)->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
        TestingLogin::asPlayer($browser, self::ORGANISER);

        $crawler = $browser->request('GET', '/en/event-actions/competition/' . self::COMPETITION, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->menuLink($crawler, 'Online timing'));

        // Olivia's player - a participant, no organiser
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/event-actions/competition/' . self::COMPETITION, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertNull($this->menuLink($crawler, 'Online timing'));
    }

    /**
     * "Manage events" lists every item's actions inline - the entry rides on the permissions every item asks anyway: the
     * page runs the same statements whether the event is online (the entry offered) or not
     */
    public function testYouOrganizeOffersItWithoutAStatementPerItem(): void
    {
        $browser = self::createClient();
        $this->connection($browser)->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
        $this->connection($browser)->executeStatement('UPDATE competition SET is_online = false WHERE id = :id', ['id' => self::COMPETITION]);
        TestingLogin::asPlayer($browser, self::ORGANISER);
        $browser->request('GET', '/en/you-organize');
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/you-organize');
        $notOffered = $this->queryCount($browser);
        self::assertCount(0, $crawler->filter('a[href^="/en/online-competitions/"]'));

        $this->connection($browser)->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', ['id' => self::COMPETITION]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::ORGANISER);
        $browser->request('GET', '/en/you-organize');
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/you-organize');

        self::assertCount(1, $crawler->filter('a[href^="/en/online-competitions/' . self::COMPETITION . '/links"]'));
        self::assertSame($notOffered, $this->queryCount($browser), implode("\n", $this->executedSql($browser)));
        // The control room's round costs statements: it is in the menu opened for one event, not in these rows
        self::assertCount(0, $crawler->filter('[data-online-control-link]'));
    }

    /**
     * "Control room" and "Join link" for whoever may open those pages, and nobody else: the team of the event - not its
     * referee, a player or a guest. Opening the control room starts nothing, also while the round runs
     */
    public function testWhoIsLedToTheControlRoomAndTheJoinLink(): void
    {
        $browser = self::createClient();
        $database = $this->connection($browser);
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
        $database->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
        $database->insert('competition_referee', ['id' => '018d0050-0000-0000-0000-000000000c01', 'competition_id' => self::COMPETITION, 'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES, 'added_at' => '2026-01-01 00:00:00']);
        $control = '/en/online-rounds/' . self::ROUND . '/control';
        $menu = '/en/event-actions/competition/' . self::COMPETITION;
        $more = '/en/manage-event/' . self::COMPETITION . '/more';
        $public = '/en/events/online-test-cup';

        TestingLogin::asPlayer($browser, self::ORGANISER);
        $crawler = $browser->request('GET', $menu . '?return=' . rawurlencode($public), server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertSame($control, parse_url((string) $this->menuLink($crawler, 'Control room'), PHP_URL_PATH));
        // The control room is a page of its own: its answer's headers count (the video's referrer)
        self::assertCount(1, $crawler->filter('a[data-online-control-link][data-turbo="false"][data-turbo-frame="_top"]'));
        $crawler = $browser->request('GET', $more);
        self::assertSame('Control room', $this->labelOf($crawler, $control, 'a[data-online-control-link]'));
        $join = $crawler->filter('a[data-online-join-link-line]');
        self::assertSame('Join link', $join->text());
        self::assertSame('/en/online-competitions/' . self::COMPETITION . '/links', parse_url((string) $join->attr('href'), PHP_URL_PATH));
        self::assertSame('online-join-link', parse_url((string) $join->attr('href'), PHP_URL_FRAGMENT));
        $line = '.mng-setting:has([data-online-join-link-line]) .mng-setting-value';
        self::assertSame('Off', $crawler->filter($line)->text());
        $database->executeStatement("UPDATE competition SET online_join_token = 'TheJoinLinkOfThisTest2' WHERE id = :id", ['id' => self::COMPETITION]);
        self::assertSame('On · nobody joined yet', $browser->request('GET', $more)->filter($line)->text());
        self::assertCount(1, $browser->request('GET', $public)->filter('a[data-round-tool="start-timer"][href="' . $control . '"]'));

        // Idle, then running: the page is only opened
        $clock = static fn (): array => (array) $database->fetchAssociative('SELECT stopwatch_status, stopwatch_started_at FROM competition_round WHERE id = :id', ['id' => self::ROUND]);
        $idle = $clock();
        $browser->request('GET', $control);
        self::assertResponseIsSuccessful();
        self::assertSame($idle, $clock());
        $database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::ROUND]);
        $running = $clock();
        self::assertCount(1, $browser->request('GET', '/en/online-competitions/' . self::COMPETITION . '/links')->filter('a[data-online-round-control]'));
        $browser->request('GET', $control);
        self::assertResponseIsSuccessful();
        self::assertSame($running, $clock());

        foreach (['referee' => PlayerFixture::PLAYER_WITH_FAVORITES, 'player' => PlayerFixture::PLAYER_REGULAR, 'guest' => null] as $who => $playerId) {
            $browser->getCookieJar()->clear();

            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            self::assertCount(0, $browser->request('GET', $public)->filter('a[href*="/control"], [data-round-tool]'), $who);
            self::assertResponseIsSuccessful();

            foreach ([$menu, $more, $control] as $page) {
                $browser->request('GET', $page);
                self::assertSame($playerId === null ? 302 : 403, $browser->getResponse()->getStatusCode(), $who . ' ' . $page);
            }
        }
    }

    /**
     * A round in a hall keeps its Round stopwatch: no way to a control room or a join link anywhere around it
     */
    public function testAnEventInAHallAndARoundWithoutOnlineTimingHaveNone(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $none = function (string $competition) use ($browser): void {
            $menu = $browser->request('GET', '/en/event-actions/competition/' . $competition, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
            self::assertResponseIsSuccessful();
            $more = $browser->request('GET', '/en/manage-event/' . $competition . '/more');
            self::assertResponseIsSuccessful();
            self::assertNull($this->menuLink($menu, 'Control room'));
            self::assertCount(0, $more->filter('[data-online-control-link], [data-online-join-link-line]'));
        };

        $none(OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        $rounds = $browser->request('GET', '/en/manage-event-rounds/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        self::assertStringStartsWith('/en/manage-round-stopwatch/', (string) $rounds->filter('[data-round-tool="stopwatch"]')->first()->attr('href'));
        self::assertCount(0, $rounds->filter('a[href*="/control"]'));

        $this->connection($browser)->executeStatement('DELETE FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);
        $none(self::COMPETITION);
    }

    /**
     * One name per page, wherever it is linked: the event's "Online timing" (personal links a section of it), a round's
     * "Online timing settings", the organiser's "Round Stopwatch" and the big clock's "Stopwatch screen"
     */
    public function testEachPageHasOneNameWhereverItIsLinked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $links = '/en/online-competitions/' . self::COMPETITION . '/links';
        $settings = '/en/online-rounds/' . self::ROUND . '/settings';
        $stopwatch = '/en/manage-round-stopwatch/' . self::ROUND;
        $screen = '/en/round-stopwatch/' . self::ROUND;

        $crawler = $browser->request('GET', $links);
        self::assertResponseIsSuccessful();
        // The event is the headline, the page's own name stands below it
        self::assertSelectorTextContains('h1', 'Online Test Cup');
        self::assertSelectorTextSame('#online-rounds-title', 'Online timing');
        self::assertSelectorTextSame('#online-links-title', 'Personal links');
        // The start button stays the action
        self::assertSame('Start timer', $this->labelOf($crawler, '/en/online-rounds/' . self::ROUND . '/control', 'a[data-online-round-start-timer]'));

        $crawler = $browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Online Test Cup');
        self::assertSelectorTextSame('.mng-section-title', 'Online timing settings');
        // The way up: the event's Online timing, by its name
        self::assertSame($links, $crawler->filter('.breadcrumb a')->last()->attr('href'));
        self::assertSame('Online timing', $this->labelOf($crawler, $links, '[data-online-tool="links"]'));
        self::assertSame('Online timing', $this->labelOf($crawler, $links, '.breadcrumb a'));
        self::assertSame('Round stopwatch', $this->labelOf($crawler, $stopwatch, '[data-online-tool="stopwatch"]'));

        $crawler = $browser->request('GET', $stopwatch);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Round stopwatch', trim($crawler->filter('title')->text()));
        self::assertSame('Stopwatch screen', $this->labelOf($crawler, $screen, '.round-clock-card a'));
        self::assertSame('Online timing settings', $this->labelOf($crawler, $settings, '[data-round-tool="online"]'));
        self::assertSame('Online timing', $this->labelOf($crawler, $links, '[data-round-tool="online-links"]'));
        // Before the start: who is ready, by the control room's own answer - and the way to who is not
        $ready = $crawler->filter('[data-stopwatch-when="idle scheduled"] > [data-controller="online-ready"]');
        self::assertSame('/en/online-rounds/' . self::ROUND . '/live.json', $ready->attr('data-online-ready-url-value'));
        // The line has its place and its words from the first paint
        self::assertNull($ready->attr('hidden'));
        self::assertSame('Checking who is ready…', $ready->filter('[data-online-ready-target="count"]:not([hidden])')->text());
        self::assertCount(1, $ready->filter('[data-online-ready-target="nobody"][hidden]'));
        self::assertSame('Who is missing?', $this->labelOf($ready, '/en/online-rounds/' . self::ROUND . '/control', 'a'));

        $crawler = $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/control');
        self::assertResponseIsSuccessful();
        self::assertSame('Online timing settings', $this->labelOf($crawler, $settings, '[data-online-tool="settings"]'));
        // The way to somebody's lost link is named like the section it opens; the page itself stays "Online timing"
        self::assertSame('Personal links', $this->labelOf($crawler, $links, '[data-online-tool="links"]'));
        self::assertSame('online-links-title', parse_url((string) $crawler->filter('[data-online-tool="links"]')->attr('href'), PHP_URL_FRAGMENT));
        self::assertSame('Online timing', $this->labelOf($crawler, $links, '.breadcrumb a'));
        self::assertSame('Stopwatch screen', $this->labelOf($crawler, $screen, '[data-online-tool="projector"]'));
        // Reset lives on the Round Stopwatch - in the ⋯ menu
        self::assertSame('Round stopwatch', $this->labelOf($crawler, $stopwatch, '[data-online-tool="stopwatch"]'));

        $crawler = $browser->request('GET', $screen);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Stopwatch screen', trim($crawler->filter('title')->text()));
        self::assertSame('Round stopwatch', $this->labelOf($crawler, $stopwatch, 'a'));
    }

    /**
     * The day's "Stage" (what every puzzler's phone shows) and the event's "Broadcast" (the director's page, venue-parts.md
     * §3 "As built: B") have one name each wherever they are linked - the director's tabs say the pages' own titles, and
     * "Studio" names neither (B4). The Stage shows its "Broadcast" tab only while the event's Broadcast is on (design §4.2).
     */
    public function testTheStageAndTheBroadcastHaveOneNameEach(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $tabsOf = static fn (Crawler $crawler): array => $crawler->filter('.online-stage-tabs a')->each(static fn (Crawler $tab): array => [trim($tab->text()), parse_url((string) $tab->attr('href'), PHP_URL_PATH)]);
        $stage = '/en/online-competitions/' . self::COMPETITION . '/stage';

        // The Broadcast off (the default): the Stage alone
        $crawler = $browser->request('GET', $stage);
        self::assertSame([['Stage', $stage]], $tabsOf($crawler));
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ChangeOnlineStageSettings(self::COMPETITION, PlayerFixture::PLAYER_ADMIN, \SpeedPuzzling\Web\Value\StageSwitch::Broadcast, true));
        $broadcast = '/en/online-competitions/' . self::COMPETITION . '/broadcast';

        foreach ([$stage => 'Stage', $broadcast => 'Broadcast'] as $page => $name) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertStringStartsWith($name . ' - ', trim($crawler->filter('title')->text()), $page);
            self::assertSame($name, trim($crawler->filter('.breadcrumb li')->last()->text()), $page);
            // The two tabs, by the pages' own names, the active one this page
            self::assertSame([['Stage', $stage], ['Broadcast', $broadcast]], $tabsOf($crawler), $page);
            self::assertSame('Stage and broadcast', $crawler->filter('.online-stage-tabs')->attr('aria-label'), $page);
            self::assertSame($name, trim($crawler->filter('.online-stage-tabs a[aria-current="page"]')->text()), $page);
            $head = $crawler->filter('title')->text() . ' ' . $crawler->filter('.breadcrumb')->text() . ' ' . $crawler->filter('.online-stage-tabs')->attr('aria-label');
            self::assertStringNotContainsString('Studio', $head, $page);
        }

        // Every way to the Stage says "Stage": the control room, the lounge's moderation, the event's More
        $crawler = $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/control');
        self::assertSame('Stage', $this->labelOf($crawler, $stage, '[data-online-tool="stage"]'));
        $crawler = $browser->request('GET', '/en/online-competitions/' . self::COMPETITION . '/moderation');
        self::assertSame('Stage', $this->labelOf($crawler, $stage, '[data-online-stage-moderation-link]'));
        $crawler = $browser->request('GET', '/en/manage-event/' . self::COMPETITION . '/more');
        self::assertStringStartsWith('Stage', (string) $this->labelOf($crawler, $stage, 'a[data-online-stage-link]'));
    }

    /**
     * The control room and the review stand in the event's frame: the event is the headline, the crumbs lead up to the
     * event's Online timing, and "Back to …" shows only for a page opened from somewhere else (`?return`)
     */
    public function testBackShowsOnlyWithAWayBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $pages = [
            '/en/online-rounds/' . self::ROUND . '/control' => 'Control room',
            '/en/online-rounds/' . self::ROUND . '/review' => 'Review',
        ];
        // The round arrow in front of the trail (_back_round.html.twig)
        $backOf = static fn (Crawler $crawler): Crawler => $crawler->filter('a.page-crumbs-back');

        foreach ($pages as $page => $name) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertStringStartsWith('Online Test Cup', trim($crawler->filter('h1')->text()), $page);
            self::assertSame($name, trim($crawler->filter('.breadcrumb li')->last()->text()), $page);
            self::assertSame('/en/online-competitions/' . self::COMPETITION . '/links', $crawler->filter('.breadcrumb a')->last()->attr('href'), $page);
            self::assertCount(0, $backOf($crawler), $page);

            $crawler = $browser->request('GET', $page . '?return=' . rawurlencode('/en/events') . '&return_title=Events');
            $back = $backOf($crawler);
            self::assertCount(1, $back, $page);
            self::assertSame('/en/events', $back->attr('href'), $page);
            self::assertSame('Back to Events', $back->attr('aria-label'), $page);
        }
    }

    /**
     * "Start in 10 s" is the one solid button of both pages that start the round, by one name
     */
    public function testStartInTenSecondsIsTheMainButtonOnBothPages(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $control = $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/control')->filter('button[data-action="online-control#startInTen"]');
        $stopwatch = $browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND)->filter('form input[name="countdown"][value="10"]')->closest('form')?->filter('button[type="submit"]');

        self::assertNotNull($stopwatch);
        self::assertSame('btn btn-primary', $control->attr('class'));
        self::assertSame('btn btn-primary', $stopwatch->attr('class'));
        // "10 s" never breaks apart where the button gets its "+ reveal 1 puzzle"
        self::assertSame(trim($control->text()), trim(str_replace("\u{a0}", ' ', $stopwatch->text())));
    }

    /**
     * The text of the first link matched by $selector whose path is $path
     */
    private function labelOf(Crawler $crawler, string $path, string $selector): null|string
    {
        foreach ($crawler->filter($selector) as $node) {
            \assert($node instanceof \DOMElement);

            if (parse_url($node->getAttribute('href'), PHP_URL_PATH) === $path) {
                return trim((string) preg_replace('/\s+/', ' ', $node->textContent));
            }
        }

        return null;
    }

    public function testARoundUsingOnlineTimingGetsItsTools(): void
    {
        self::bootKernel();
        $this->viewer(PlayerFixture::PLAYER_ADMIN);

        $tools = $this->roundTools(self::ROUND, true);

        self::assertSame('/en/online-rounds/' . self::ROUND . '/settings?return=/en/x&return_title=Rounds', $tools['online'] ?? null);
        self::assertSame('/en/online-competitions/' . self::COMPETITION . '/links?return=/en/x&return_title=Rounds', $tools['online-links'] ?? null);
    }

    public function testNoOtherRoundGetsThem(): void
    {
        self::bootKernel();
        $this->viewer(PlayerFixture::PLAYER_ADMIN);
        $this->addRoundWithoutOnlineTiming();

        // A round of the online event that does not use online timing
        self::assertArrayNotHasKey('online', $this->roundTools(self::ROUND_WITHOUT, true));
        // A round of an in-person event: not even asked - no statement
        self::assertSame(0, $this->statementsOf(fn () => $this->roundTools(OfficialResultsFixture::ROUND_GROUP_A, false)));
        self::assertArrayNotHasKey('online', $this->roundTools(OfficialResultsFixture::ROUND_GROUP_A, false));
    }

    public function testAViewerWithoutCompetitionEditGetsNoTools(): void
    {
        self::bootKernel();
        // The Results Cup's organiser - not an organiser of the Online Test Cup
        $this->viewer(self::ORGANISER);

        self::assertArrayNotHasKey('online', $this->roundTools(self::ROUND, true));
        self::assertArrayNotHasKey('online-links', $this->roundTools(self::ROUND, true));
    }

    /**
     * Before the flag was retired a viewer it was off for cost no statement; now a signed-in viewer costs two per page
     * (the event's rounds, the COMPETITION_EDIT check - both read once, D1), a guest still costs none.
     */
    public function testWhatAViewerWithoutCompetitionEditCosts(): void
    {
        self::bootKernel();
        $request = Request::create('/en/manage-event-rounds/x');
        $request->setLocale('en');
        self::getContainer()->get(RequestStack::class)->push($request);

        self::assertSame(0, $this->statementsOf(fn () => $this->roundTools(self::ROUND, true)));

        $this->viewer(self::ORGANISER);
        self::getContainer()->get(RetrieveLoggedUserProfile::class)->getProfile();

        self::assertSame(2, $this->statementsOf(function (): void {
            $this->roundTools(self::ROUND, true);
            $this->roundTools(self::ROUND, true);
        }));
    }

    public function testTheRoundsOfAnEventAreReadOnceForAllItsRounds(): void
    {
        self::bootKernel();
        $this->viewer(PlayerFixture::PLAYER_ADMIN);
        $this->addRoundWithoutOnlineTiming();
        // Every page has read the viewer's profile already
        self::getContainer()->get(RetrieveLoggedUserProfile::class)->getProfile();

        self::assertSame(1, $this->statementsOf(function (): void {
            $this->roundTools(self::ROUND, true);
            $this->roundTools(self::ROUND_WITHOUT, true);
            $this->roundTools(self::ROUND, true);
        }));
    }

    public function testTheRoundsPageLinksThem(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/manage-event-rounds/' . self::COMPETITION);

        self::assertResponseIsSuccessful();
        $online = $crawler->filter('[data-round-tool="online"]');
        self::assertCount(1, $online);
        self::assertStringStartsWith('/en/online-rounds/' . self::ROUND . '/settings', (string) $online->attr('href'));
        self::assertCount(1, $crawler->filter('[data-round-tool="online-links"]'));
    }

    /**
     * @return array<string, string> tool => href
     */
    private function roundTools(string $roundId, bool $isOnline): array
    {
        $html = self::getContainer()->get(Environment::class)->render('official_results/_round_tool_links.html.twig', [
            'round_id' => $roundId,
            'is_online' => $isOnline,
            'return_url' => '/en/x',
            'return_title' => 'Rounds',
        ]);

        $tools = [];

        foreach ((new Crawler('<div>' . $html . '</div>'))->filter('[data-round-tool]') as $link) {
            \assert($link instanceof \DOMElement);
            $tools[$link->getAttribute('data-round-tool')] = urldecode($link->getAttribute('href'));
        }

        return $tools;
    }

    private function viewer(string $playerId): void
    {
        $request = Request::create('/en/manage-event-rounds/x');
        $request->setLocale('en');
        self::getContainer()->get(RequestStack::class)->push($request);
        TestingViewer::signIn(self::getContainer(), $playerId);
    }

    private function statementsOf(callable $render): int
    {
        /** @var DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $render();

        $statements = 0;

        foreach ($holder->getData() as $queries) {
            $statements += is_array($queries) ? count($queries) : 0;
        }

        return $statements;
    }

    private function addRoundWithoutOnlineTiming(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug)
             VALUES (:id, :competition, 'Round Without', 30, " . TestClock::SQL_NOW . " + INTERVAL '25 days', 'round-without')",
            ['id' => self::ROUND_WITHOUT, 'competition' => self::COMPETITION],
        );
    }

    private function menuLink(Crawler $crawler, string $label): null|string
    {
        foreach ($crawler->filter('[data-manage-items] > li > a.mng-menu-item') as $link) {
            \assert($link instanceof \DOMElement);

            if (trim($link->textContent) === $label) {
                return $link->getAttribute('href');
            }
        }

        return null;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }
}
