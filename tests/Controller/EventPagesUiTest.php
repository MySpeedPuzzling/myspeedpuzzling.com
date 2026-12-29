<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventDetailFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The edition and one-time event pages (docs/features/events-page/detail-pages.md "Edition page and one-time event
 * page"): the header, the rounds timeline - folding, the next round, times and zones, puzzles in their round, secret
 * puzzles, links per round - and Taking part.
 */
final class EventPagesUiTest extends WebTestCase
{
    use FoldAssertions;

    private const string SEASON_ONE_URL = '/en/series/moonlight-sprint-league/season-one';
    private const string HILLTOP_URL = '/en/events/hilltop-puzzle-weekend';

    public function testSeasonOneFoldsTheEarlierRoundAndHighlightsTheNextOne(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        // Rounds on separate dates: "Coming up" soonest first, then "Past" newest first with the folded ones after it
        self::assertSame(
            [EventsPageFixture::ROUND_SPRINT_3, EventsPageFixture::ROUND_SPRINT_4, EventsPageFixture::ROUND_SPRINT_2, EventsPageFixture::ROUND_SPRINT_1],
            $crawler->filter('li.ev-round')->each(static fn (Crawler $round): string => substr((string) $round->attr('id'), strlen('round-'))),
        );
        self::assertSame(
            ['Coming up', 'Past'],
            $crawler->filter('[data-event-rounds] h3.ev-rounds-group-title')->each(static fn (Crawler $title): string => trim($title->text())),
        );
        // The round names sit one level under the group headings
        self::assertCount(4, $crawler->filter('h4.ev-round-title'));

        // Sprint 1 (past) behind "Show 1 earlier round"; Sprint 2, the latest past one, stays in sight
        $earlier = $crawler->filter('details[data-testid="earlier-rounds"]');
        self::assertCount(1, $earlier);
        self::assertFolds([''], $earlier);
        self::assertSame('Hide earlier rounds', $earlier->filter('.fold-when-open')->text());
        self::assertSame('Show 1 earlier round', trim($earlier->filter('.fold-when-closed')->text()));
        self::assertCount(1, $earlier->filter('#round-' . EventsPageFixture::ROUND_SPRINT_1));
        self::assertCount(0, $earlier->filter('#round-' . EventsPageFixture::ROUND_SPRINT_2));
        // The controller that opens it for a #round-<id> link is there only because something is folded
        self::assertSame('fold', $crawler->filter('[data-event-rounds]')->attr('data-controller'));

        // Sprint 3 is the next round: highlighted, announced, counted down, its secret puzzle not announced
        $next = $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_3);
        self::assertStringContainsString('ev-round-next', (string) $next->attr('class'));
        self::assertStringContainsString('Next round:', $next->filter('.ev-round-title .visually-hidden')->text());
        self::assertCount(1, $next->filter('.ev-when'));
        self::assertStringContainsString('Puzzles not announced yet', $next->text());
        self::assertCount(0, $next->filter('[data-round-puzzle]'));
        self::assertSame('past', $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_2)->attr('data-round-status'));
        self::assertSame('later', $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_4)->attr('data-round-status'));
    }

    public function testTheSecretPuzzleOfTheNextRoundIsNowhereInThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_03, (string) $browser->getResponse()->getContent());
    }

    public function testRoundsLinkTheirResultsAndAddMyTime(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        $sprint1 = $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_1);
        self::assertSame(self::SEASON_ONE_URL . '/results/sprint-1', $sprint1->filter('[data-round-results-link]')->attr('href'));
        // One puzzle with its picture shown: the add-time form gets it pre-selected
        self::assertSame(
            sprintf('/en/puzzle-add/%s?competition=%s', PuzzleFixture::PUZZLE_500_01, EventsPageFixture::EDITION_SPRINT_SEASON),
            $sprint1->filter('[data-round-add-time]')->attr('href'),
        );
        // A round with results is a card leading to them (detail-pages.md "Results on the event page"): its name, and its
        // puzzle's name and picture; the puzzle page is a small link of its own
        self::assertSame(self::SEASON_ONE_URL . '/results/sprint-1', $sprint1->filter('[data-round-card-link]')->attr('href'));
        $puzzle = $sprint1->filter(sprintf('[data-round-puzzle="%s"]', PuzzleFixture::PUZZLE_500_01));
        self::assertSame(self::SEASON_ONE_URL . '/results/sprint-1', $puzzle->filter('a.puzzle-row-name')->attr('href'));
        self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, $puzzle->filter('[data-round-puzzle-page]')->attr('href'));

        // Nobody logged a time in Sprint 2 - no results page to link
        $sprint2 = $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_2);
        self::assertCount(0, $sprint2->filter('[data-round-results-link]'));
        self::assertCount(1, $sprint2->filter('[data-round-add-time]'));
        // ... so neither the card nor its puzzle lead anywhere but the puzzle page
        self::assertCount(0, $sprint2->filter('[data-round-card-link], [data-round-puzzle-page], [data-round-puzzle-results]'));

        // Two or more rounds: the Results block first - the latest finished round's top 3 with "All results"
        $preview = $crawler->filter('[data-event-results-first] [data-results-preview]');
        self::assertCount(1, $preview);
        self::assertSame(self::SEASON_ONE_URL . '/results/sprint-1', $preview->filter('[data-results-preview-all]')->attr('href'));
        self::assertGreaterThan(0, $preview->filter('tbody tr')->count());
        self::assertLessThanOrEqual(3, $preview->filter('tbody tr')->count());

        // Rounds that have not started offer neither
        self::assertCount(0, $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_3 . ' [data-round-add-time]'));
        self::assertCount(0, $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_4 . ' [data-round-results-link]'));
    }

    public function testAGuestGetsNoAddMyTime(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-round-add-time]'));
        self::assertCount(1, $crawler->filter('[data-round-results-link]'));
    }

    public function testOnlineRoundsNameTheEventsZoneAndLeaveRoomForTheVisitorsTime(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            ['Eastern Time', 'Eastern Time', 'Eastern Time', 'Eastern Time'],
            $crawler->filter('li.ev-round [data-round-zone]')->each(static fn (Crawler $zone): string => $zone->text()),
        );
        self::assertSame(['22:00', '22:00', '22:00', '22:00'], $crawler->filter('li.ev-round time[data-event-time]')->each(static fn (Crawler $time): string => $time->text()));
        self::assertCount(4, $crawler->filter('li.ev-round [data-local-time][hidden]'));
        self::assertSame('event-local-time', $crawler->filter('.ev-detail')->attr('data-controller'));
        self::assertStringContainsString('Times are in Eastern Time', $crawler->filter('.ev-detail-side')->text());
    }

    public function testEditionHeaderCarriesTheSeriesAndItsFacts(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            ['/en/events', '/en/series/moonlight-sprint-league'],
            $crawler->filter('.ev-crumbs a')->each(static fn (Crawler $link): string => (string) $link->attr('href')),
        );
        self::assertSame('Season One', trim($crawler->filter('h1')->text()));
        $facts = $crawler->filter('.ev-detail-facts')->text();
        self::assertStringContainsString('Online', $facts);
        self::assertStringContainsString('Recurring', $facts);
        self::assertStringContainsString('4 rounds', $facts);
        // Phones: how many rounds have results, and the way to the next round, which stands below the results - without its
        // date: that stands at the round alone
        $strip = $crawler->filter('[data-event-facts]');
        self::assertSame(['Next round: Sprint 3', '1 round with results'], $strip->filter('li')->each(static fn (Crawler $fact): string => trim($fact->text())));
        self::assertSame('#round-' . EventsPageFixture::ROUND_SPRINT_3, $strip->filter('a')->attr('href'));
        // The side column: part of the series, the same way to the next round
        $side = $crawler->filter('.ev-detail-side');
        self::assertSame('/en/series/moonlight-sprint-league', $side->filter('a')->first()->attr('href'));
        self::assertSame('Sprint 3', trim($side->filter('a[href="#round-' . EventsPageFixture::ROUND_SPRINT_3 . '"]')->closest('dd')?->text() ?? ''));
        // The event's time and the visitor's own one stand at the round
        self::assertCount(1, $crawler->filter('#round-' . EventsPageFixture::ROUND_SPRINT_3 . ' [data-local-time]'));
    }

    public function testMultiDayChampionshipInPersonHasALeafPerRoundAndOnlyItsOwnZone(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        $rounds = $crawler->filter('li.ev-round');
        self::assertCount(3, $rounds);
        // Its next round is the first one in sight: the date stands there alone, nothing links it from above
        self::assertCount(0, $crawler->filter('[data-event-facts]'));
        self::assertCount(0, $crawler->filter('.ev-detail-side a[href^="#round-"]'));
        // Fri-Sun is one session: the weekend's own order, no "Coming up" / "Past" groups
        self::assertSame(
            [EventDetailFixture::ROUND_HILLTOP_FRI],
            array_slice($rounds->each(static fn (Crawler $round): string => substr((string) $round->attr('id'), strlen('round-'))), 0, 1),
        );
        self::assertCount(0, $crawler->filter('.ev-rounds-group-title'));
        self::assertCount(3, $crawler->filter('h3.ev-round-title'));
        self::assertCount(3, $rounds->filter('.ev-leaf'));
        self::assertCount(0, $crawler->filter('.ev-round-same-day'));
        // In person or online is the whole event's: its head says it, the rounds do not repeat it
        self::assertStringNotContainsString('In person', $rounds->text());
        // Nothing folded before the event; the Friday round is the next one
        self::assertCount(0, $crawler->filter('details[data-testid="earlier-rounds"]'));
        self::assertNull($crawler->filter('[data-event-rounds]')->attr('data-controller'));
        self::assertSame('next', $crawler->filter('#round-' . EventDetailFixture::ROUND_HILLTOP_FRI)->attr('data-round-status'));
        self::assertSame(
            ['solo', 'duo', 'solo'],
            $rounds->filter('[data-round-category]')->each(static fn (Crawler $pill): string => (string) $pill->attr('data-round-category')),
        );
        self::assertSame(['18:00', '10:00', '10:00'], $rounds->filter('time[data-event-time]')->each(static fn (Crawler $time): string => $time->text()));
        self::assertSame(
            ['Central European Time', 'Central European Time', 'Central European Time'],
            $rounds->filter('[data-round-zone]')->each(static fn (Crawler $zone): string => $zone->text()),
        );
        // In person: never a second time, no controller for it
        self::assertCount(0, $crawler->filter('[data-local-time]'));
        self::assertNull($crawler->filter('.ev-detail')->attr('data-controller'));
        self::assertStringContainsString('where the event takes place', $crawler->filter('.ev-detail-side')->text());
        self::assertStringContainsString('3 rounds', $crawler->filter('.ev-detail-facts')->text());
    }

    public function testAPictureHiddenUntilTheRoundStartsShowsATileAndNoLink(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        $round = $crawler->filter('#round-' . EventDetailFixture::ROUND_HILLTOP_SAT);
        $puzzle = $round->filter('[data-round-puzzle=""]');
        self::assertCount(1, $puzzle);
        self::assertCount(1, $puzzle->filter('.puzzle-row-secret'));
        self::assertCount(0, $puzzle->filter('img'));
        self::assertCount(0, $puzzle->filter('a'));
        self::assertStringContainsString('Picture revealed when the round starts', $puzzle->text());
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_04, $round->outerHtml(), 'Nothing in the round leads to the puzzle');
        self::assertStringNotContainsString('/en/puzzle/' . PuzzleFixture::PUZZLE_500_04, (string) $browser->getResponse()->getContent());
    }

    public function testRoundsOnTheSameDayShowTheDateOnce(): void
    {
        $browser = self::createClient();
        // The Sunday final moves to Saturday afternoon - two rounds on one day
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round SET starts_at = (SELECT starts_at FROM competition_round WHERE id = :saturday) + INTERVAL '4 hours' WHERE id = :sunday",
            ['saturday' => EventDetailFixture::ROUND_HILLTOP_SAT, 'sunday' => EventDetailFixture::ROUND_HILLTOP_SUN],
        );

        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        $sameDay = $crawler->filter('.ev-round-same-day');
        self::assertCount(1, $sameDay);
        self::assertSame('round-' . EventDetailFixture::ROUND_HILLTOP_SUN, $sameDay->attr('id'));
        // A screen reader still hears its date
        self::assertNotSame('', trim($sameDay->filter('.ev-round-title .visually-hidden')->text()));
    }

    public function testEditionStarFollowsTheSeries(): void
    {
        $browser = self::createClient();
        // PLAYER_REGULAR follows Harbor Jigsaw Nights
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/series/harbor-jigsaw-nights/session-1');

        $this->assertResponseIsSuccessful();
        $star = $crawler->filter('.ev-detail-actions button.ev-star-labelled');
        self::assertCount(1, $star);
        self::assertSame('true', $star->attr('aria-pressed'));
        self::assertSame('Following series', trim($star->filter('[data-follow-text]')->text()));
        self::assertNull($star->attr('aria-label'));
    }

    public function testOneTimeEventStarFollowsItself(): void
    {
        $browser = self::createClient();
        // PLAYER_REGULAR follows Meadow Puzzle Championship
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/events/meadow-puzzle-championship');

        $this->assertResponseIsSuccessful();
        $star = $crawler->filter('.ev-detail-actions button.ev-star-labelled');
        self::assertSame('true', $star->attr('aria-pressed'));
        self::assertSame('Following', trim($star->filter('[data-follow-text]')->text()));
        // Its external registration link, in the header (the event has no rounds to carry it)
        self::assertCount(1, $crawler->filter('.ev-detail-actions a[href^="https://example.com/meadow/register"]'));
    }

    public function testAGuestGetsTheSignInFollowLink(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/events/meadow-puzzle-championship');

        $this->assertResponseIsSuccessful();
        $star = $crawler->filter('.ev-detail-actions a.ev-star-guest');
        self::assertCount(1, $star);
        self::assertSame('Follow', trim($star->filter('[data-follow-text]')->text()));
        self::assertStringStartsWith('/login', (string) $star->attr('href'));
    }

    public function testManagedRegistrationLinksDownToTheRegistrationCard(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/events/riverside-puzzle-open');

        $this->assertResponseIsSuccessful();
        self::assertSame('Registration', trim($crawler->filter('.ev-detail-actions a[href="#registration"]')->text()));
        $card = $crawler->filter('#registration');
        self::assertCount(1, $card);
        self::assertNotNull($card->attr('data-registration-card'));
        // The card sits in Taking part
        self::assertCount(1, $crawler->filter('#taking-part #registration'));
        // No "I'm going" next to a managed registration
        self::assertCount(0, $crawler->filter(sprintf('.ev-detail-actions a[href="/en/join-event/%s"]', EventsPageFixture::COMPETITION_RIVERSIDE_OPEN)));
    }

    public function testImGoingInTheHeaderAndYoureGoingLinksToTakingPart(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // Not going yet: "I'm going!" in the header
        $crawler = $browser->request('GET', self::HILLTOP_URL);
        $this->assertResponseIsSuccessful();
        self::assertSame("I'm going!", trim($crawler->filter(sprintf('.ev-detail-actions a[href="/en/join-event/%s"]', EventDetailFixture::COMPETITION_HILLTOP_WEEKEND))->text()));

        $browser->request('GET', '/en/join-event/' . EventDetailFixture::COMPETITION_HILLTOP_WEEKEND);
        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString("You're going!", $crawler->filter('.ev-detail-actions a[href="#taking-part"]')->text());
        self::assertCount(1, $crawler->filter(sprintf('#taking-part form[action="/en/leave-event/%s"]', EventDetailFixture::COMPETITION_HILLTOP_WEEKEND)));
    }

    public function testAnEditionThatIsNotPublicHasNoStarNoResultsAndNoAddMyTime(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => EventsPageFixture::EDITION_SPRINT_SEASON],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::SEASON_ONE_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(4, $crawler->filter('li.ev-round'));
        self::assertCount(0, $crawler->filter('.ev-star'));
        self::assertCount(0, $crawler->filter('[data-round-results-link]'));
        self::assertCount(0, $crawler->filter('[data-round-add-time]'));
        self::assertCount(0, $crawler->filter('[data-header-add-time]'));
    }

    public function testAPastEventOffersAddMyTimeOnceInTheHeader(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $lastYear = (int) self::getContainer()->get(ClockInterface::class)->now()->format('Y') - 1;
        $crawler = $browser->request('GET', '/en/events/valley-speed-puzzle-cup-' . $lastYear);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-header-add-time]'));
        self::assertCount(0, $crawler->filter('.ev-taking-part a[href^="/en/add-time"], .ev-taking-part a[href*="competition="]'));
    }

    public function testALongEditionWithoutRoundsRunsUntilItsEndInTheHeader(): void
    {
        // Lakeside Clock Marathon: from 30 days ago to 400 days ahead, no rounds
        $crawler = self::createClient()->request('GET', '/en/series/lakeside-clock-marathon/marathon');

        $this->assertResponseIsSuccessful();
        $facts = $crawler->filter('.ev-detail-facts .ev-detail-fact')->each(static fn (Crawler $fact): string => trim($fact->text()));
        self::assertCount(1, array_filter($facts, static fn (string $fact): bool => str_starts_with($fact, 'Runs until')), implode(' | ', $facts));
    }

    public function testTheSideZoneNoteOnlyWhileEveryRoundSharesTheZone(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::HILLTOP_URL);
        self::assertCount(1, $crawler->filter('.ev-detail-side .ev-side-note'));

        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round SET timezone = 'America/New_York' WHERE id = :id",
            ['id' => EventDetailFixture::ROUND_HILLTOP_SUN],
        );

        // Each round names its own zone - one note naming the first would be wrong
        $crawler = $browser->request('GET', self::HILLTOP_URL);
        self::assertCount(0, $crawler->filter('.ev-detail-side .ev-side-note'));
    }

    public function testAnUnapprovedEventHasNoStar(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/events/unapproved-puzzle-event');

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.ev-star'));
        self::assertCount(0, $crawler->filter(sprintf('.ev-detail-actions a[href="/en/join-event/%s"]', CompetitionFixture::COMPETITION_UNAPPROVED)));
    }

    public function testOrganiserGetsTheMenuAndTheRoundTools(): void
    {
        $browser = self::createClient();
        // PLAYER_ADMIN created Hilltop Puzzle Weekend
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.ev-detail-actions .ev-manage'));
        self::assertCount(3, $crawler->filter('li.ev-round [data-organiser-round-links]'));
    }

    public function testAnOnlineRoundsOrganiserIsOfferedTheStartOnTheEventPage(): void
    {
        $browser = self::createClient();
        // PLAYER_ADMIN set up the Online Test Cup, its round uses online timing (OnlineRoundsFixture)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/events/online-test-cup');

        $this->assertResponseIsSuccessful();
        $start = $crawler->filter('li#round-' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . ' [data-organiser-round-links] [data-round-tool="start-timer"]');
        self::assertCount(1, $start);
        self::assertSame('Start timer', $start->text());
        self::assertSame('/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control', $start->attr('href'));

        // The one round has a time already (somebody solved it in advance): its results take the row's place, and it is
        // still to come - the button stays the start
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = :round, competition_id = :event WHERE id = :id', ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'event' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => PuzzleSolvingTimeFixture::TIME_01]);
        $results = $browser->request('GET', '/en/events/online-test-cup')->filter('[data-event-results-inline]');
        self::assertSame('Start timer', $results->filter('[data-round-tool="start-timer"]')->text());
        self::assertSame($start->attr('href'), $results->filter('[data-round-tool="start-timer"]')->attr('href'));

        // An in-person event's rounds have no online clock to start
        $crawler = $browser->request('GET', self::HILLTOP_URL);
        self::assertCount(0, $crawler->filter('[data-round-tool="start-timer"]'));

        // Nobody else gets it (the fixture's event is a draft - published here, so others see its page at all)
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET is_draft = false WHERE id = :id',
            ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/events/online-test-cup');
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-round-tool="start-timer"]'));
    }

    public function testAPlayerGetsNeitherTheMenuNorTheRoundTools(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.ev-manage'));
        self::assertCount(0, $crawler->filter('[data-organiser-round-links]'));
    }

    public function testReturnUrlPutsTheBackButtonAboveTheBreadcrumb(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::HILLTOP_URL . '?return=/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        $back = $crawler->filter(sprintf('a[href="/en/puzzle/%s"]', PuzzleFixture::PUZZLE_500_01));
        self::assertCount(1, $back);
        $content = (string) $browser->getResponse()->getContent();
        self::assertLessThan(
            strpos($content, 'class="ev-crumbs"'),
            strpos($content, sprintf('href="/en/puzzle/%s"', PuzzleFixture::PUZZLE_500_01)),
        );
    }

    /**
     * A one-round edition's header also says when its round starts, in the event's zone, named (docs/features/
     * events-page/high-frequency-series.md P30) - with two or more rounds each round's row says it
     */
    public function testAOneRoundEditionsHeaderSaysItsStartTime(): void
    {
        $browser = self::createClient();
        $scenario = new SeriesEditionScenario(self::getContainer());
        $day = TestClock::now()->modify('+5 days')->format('Y-m-d');
        $editionId = $scenario->edition($scenario->series(), 'Jam No. 219', $day);
        $scenario->round($editionId, RoundCategory::Duo, $day . ' 19:00', 'Europe/Berlin');
        $path = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT cs.slug || '/' || c.slug FROM competition c INNER JOIN competition_series cs ON cs.id = c.series_id WHERE c.id = :id",
            ['id' => $editionId],
        );
        self::assertIsString($path);

        $crawler = $browser->request('GET', '/en/series/' . $path);

        $this->assertResponseIsSuccessful();
        $time = $crawler->filter('.ev-detail-facts [data-header-round-time]');
        self::assertCount(1, $time);
        self::assertSame('19:00', $time->filter('time[data-event-time]')->text());
        self::assertSame('Central European Time', $time->filter('[data-round-zone]')->text());
        self::assertCount(1, $time->filter('[data-local-time][hidden]'), 'online: the visitor\'s own time is filled in the browser');
        // The round's category pill in the timeline, as before
        self::assertSame('Pair', trim($crawler->filter('li.ev-round [data-round-category]')->text()));

        self::assertCount(0, $browser->request('GET', self::SEASON_ONE_URL)->filter('[data-header-round-time]'), 'four rounds');
    }

    public function testWithoutAReturnUrlThereIsNoBackButton(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::HILLTOP_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('main .btn-outline-secondary .bi-chevron-left'));
    }
}
