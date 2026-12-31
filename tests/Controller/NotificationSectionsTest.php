<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\NotificationsDropdownController;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\NotificationsPage;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The two lists behind the bell under their headings (docs/features/notifications.md "Two lists", "The headings",
 * "Folding"): news about the reader - new or of today on top, then by days - with one line for the times of the puzzlers
 * they follow; those have a list of their own, where one puzzler's three finishes of a day are one row, never a Hidden
 * Puzzler's nor a secret puzzle's.
 */
final class NotificationSectionsTest extends WebTestCase
{
    private const string READER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string FINISH = NotificationType::SubscribedPlayerAddedTime->value;
    private const string NEWS = NotificationType::UnlistedPuzzlesFound->value;
    private const string LINE = 'the line for the times';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
        TestingLogin::asPlayer($this->browser, self::READER);
    }

    public function testTheBellHasNewsAboutTheReaderAndOneLineForTheTimes(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 40);
        $this->add(self::FINISH, minutesAgo: 60 * 24 * 3, read: true);
        $this->add(self::FINISH, minutesAgo: 60 * 24 * 30, read: true);
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 31, read: true);

        $list = $this->dropdown();
        self::assertSame(['New for you *' => [self::NEWS], self::LINE => '1 new time', 'Earlier' => [self::NEWS]], $this->sections($list));
        self::assertStringEndsWith('?since=' . $list->filter('[data-looked-at]')->attr('data-looked-at'), (string) $list->filter('.ntf-times-line')->attr('href'), 'The same look');

        // Everything was seen: the line still leads to the older ones, without a number or a mark
        $this->seenFiveMinutesAgo();
        $page = $this->page();
        self::assertSame([self::LINE => 'Times from people you follow', 'Earlier' => [self::NEWS, self::NEWS]], $this->sections($page));
        $line = $page->filter('.ntf-times-line');
        self::assertSame('/en/notifications/times', $line->attr('href'));
        self::assertNull($line->attr('data-new'));
        self::assertCount(0, $page->filter('.ntf-times .ntf-heading, .ntf-times .is-new, .ntf-times .lb-avatar'));

        self::assertSame([
            'Today' => [self::FINISH],
            'This week' => [self::FINISH],
            'Earlier' => [self::FINISH],
        ], $this->sections($this->times()));
    }

    public function testWhatTheBellHasMarkedReadIsStillNewBehindItsLine(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        $this->add(self::FINISH, minutesAgo: 60 * 24 * 3, read: true);

        // From the page the sitting knows it, from the dropdown its address
        $this->page();
        self::assertSame(['New finishes *' => [self::FINISH], 'This week' => [self::FINISH]], $this->sections($this->times()));

        $this->seenFiveMinutesAgo();
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, self::READER);
        $this->add(self::FINISH, minutesAgo: 0);
        $address = $this->dropdown()->filter('.ntf-times-line')->attr('href');
        self::assertNotNull($address);
        self::assertSame(['New finishes *' => [self::FINISH], 'Today' => [self::FINISH], 'This week' => [self::FINISH]], $this->sections($this->browser->request('GET', $address)));
    }

    public function testWithTimesOnlyTheBellSaysThatNothingIsAboutTheReader(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);

        foreach ([[$this->dropdown(), 'bell-nothing-about-you'], [$this->page(), 'notifications-nothing-about-you']] as [$list, $testId]) {
            self::assertCount(1, $list->filter("[data-testid=\"{$testId}\"]"));
            self::assertSame([self::LINE], array_keys($this->sections($list)));
        }

        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
        self::assertCount(0, $this->page()->filter('.ntf-times'), 'Nothing to lead to');
        self::assertCount(0, $this->dropdown()->filter('.ntf-times'));

        // With news about the reader "Show all" stays (_notifications.scss)
        $this->add(self::FINISH, minutesAgo: 1);
        self::assertCount(1, $this->dropdown()->filter('.ntf-times-alone'));
        $this->add(self::NEWS, minutesAgo: 1);
        self::assertCount(0, $this->dropdown()->filter('.ntf-times-alone'));
    }

    public function testTheLineCountsUpToTheCapAndShowsThreeFaces(): void
    {
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $minutesAgo => $player) {
            $this->add(self::FINISH, $minutesAgo, time: $this->timesOf($player, 1)[0]);
        }
        self::assertSame('3 new times', $this->sections($this->page())[self::LINE] ?? null);
        self::assertCount(3, $this->page()->filter('.ntf-times-who .lb-avatar'));

        for ($i = 0; $i < GetNotifications::BADGE_CAP; $i++) {
            $this->add(self::FINISH, minutesAgo: 5);
        }
        self::assertSame('99+ new times', $this->sections($this->page())[self::LINE] ?? null);
    }

    /** Who hides themselves has no face there, and somebody blocked is not even counted */
    public function testTheLineShowsNoHiddenPuzzlerAndCountsNobodyBlocked(): void
    {
        $this->db()->executeStatement('DELETE FROM private_profile_viewer');
        $this->db()->executeStatement('UPDATE player SET is_private = true, name = :name WHERE id = :id', ['name' => 'Quiet Iris', 'id' => PlayerFixture::PLAYER_REGULAR]);
        $this->add(self::FINISH, minutesAgo: 1, time: $this->timesOf(PlayerFixture::PLAYER_REGULAR, 1)[0]);
        $this->add(self::FINISH, minutesAgo: 2, time: $this->timesOf(PlayerFixture::PLAYER_WITH_STRIPE, 1)[0]);

        $line = $this->page()->filter('.ntf-times');
        self::assertStringContainsString('2 new times', $line->text());
        self::assertCount(1, $line->filter('.lb-avatar'));
        self::assertStringNotContainsString('Quiet Iris', $line->outerHtml());

        $this->db()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :reader, :blocked, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'reader' => self::READER, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $line = $this->page()->filter('.ntf-times');
        self::assertStringContainsString('1 new time', $line->text());
        self::assertCount(0, $line->filter('.lb-avatar'));
        self::assertCount(1, $this->times()->filter('.ntf-row'));
    }

    public function testTodaysNewsKeepsItsPlaceAfterItWasSeen(): void
    {
        $this->add(self::NEWS, minutesAgo: 0, read: true);
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 40, read: true);
        $this->add(self::FINISH, minutesAgo: 0, read: true);

        self::assertSame(['For you' => [self::NEWS], self::LINE => 'Times from people you follow', 'Earlier' => [self::NEWS]], $this->sections($this->page()));
    }

    public function testShowMoreGoesOnInTheListItStandsIn(): void
    {
        for ($i = 0; $i <= NotificationsPage::PAGE_SIZE; $i++) {
            $this->add(self::FINISH, minutesAgo: 60 * 24 * $i);
            $this->add(self::NEWS, minutesAgo: 60 * 24 * $i);
        }

        foreach (['/en/notifications' => self::NEWS, '/en/notifications/times' => self::FINISH] as $address => $type) {
            $page = $this->browser->request('GET', $address);
            self::assertCount(NotificationsPage::PAGE_SIZE, $page->filter('.ntf-row'));

            // It goes on in the section of the page before - no second heading over it, and no second line
            $more = $page->filter('.ntf-page-more a')->attr('href');
            self::assertNotNull($more);
            self::assertStringStartsWith($address . '?', $more);
            $next = $this->browser->request('GET', $more, server: ['HTTP_TURBO_FRAME' => 'notifications-from-' . NotificationsPage::PAGE_SIZE]);
            self::assertSame(['' => [$type]], $this->sections($next));
            self::assertCount(1, $next->filter('.ntf-section.is-continued'));
        }
    }

    public function testShowMoreGoesOnInTheSameOrderHoursLater(): void
    {
        for ($i = 0; $i <= NotificationsPage::PAGE_SIZE; $i++) {
            $this->add(self::NEWS, minutesAgo: 60 * 24 * ($i + 2));
        }
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 60);
        $this->add(self::NEWS, minutesAgo: 0, read: true);

        // Opened yesterday at 23:00, when all were new and the last one was seen and of that day; the app's tab stayed open
        $look = TestClock::now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)->modify('-1 hour');
        $this->db()->executeStatement("UPDATE player SET timezone = 'UTC' WHERE id = :reader", ['reader' => self::READER]);
        $this->db()->executeStatement('UPDATE notification SET read_at = :look WHERE player_id = :reader AND read_at IS NULL', ['reader' => self::READER, 'look' => $look->format('Y-m-d H:i:s')]);
        $this->db()->executeStatement('UPDATE notification SET notified_at = :day, read_at = :day WHERE player_id = :reader AND read_at <> :look', [
            'reader' => self::READER,
            'look' => $look->format('Y-m-d H:i:s'),
            'day' => $look->modify('-5 hours')->format('Y-m-d H:i:s'),
        ]);

        $next = $this->browser->request(
            'GET',
            '/en/notifications?offset=' . NotificationsPage::PAGE_SIZE . '&since=' . $look->getTimestamp(),
            server: ['HTTP_TURBO_FRAME' => 'notifications-from-' . NotificationsPage::PAGE_SIZE],
        );

        // The page before had 30 of the 33: all but one were new, that one of the look's day
        self::assertSame(['' => [self::NEWS, self::NEWS, self::NEWS]], $this->sections($next));
    }

    public function testTheListOfTimesMarksOnlyThemRead(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        $this->add(self::NEWS, minutesAgo: 2);

        $times = $this->times();
        self::assertSame(['New finishes *' => [self::FINISH]], $this->sections($times));
        self::assertSame('Times', $times->filter('h1')->text(), 'True also when nothing in it is new');
        self::assertNull($times->filter('#notifications-unread-count')->attr('data-finishes'));
        self::assertSame('1', $times->filter('#notifications-unread-count')->attr('value'), 'The number stays');
        self::assertSame(
            [self::NEWS],
            $this->db()->fetchFirstColumn('SELECT type FROM notification WHERE player_id = :reader AND read_at IS NULL', ['reader' => self::READER]),
        );
        self::assertCount(1, $times->filter('.web-back a[href="/en/notifications"]'));
    }

    public function testThreeFinishesOfOneDayAreOneRowAndTwoStayTwo(): void
    {
        $john = $this->timesOf(PlayerFixture::PLAYER_REGULAR, 3);
        $sarah = $this->timesOf(PlayerFixture::PLAYER_WITH_STRIPE, 2);
        foreach ([...$john, ...$sarah] as $time) {
            $this->add(self::FINISH, minutesAgo: 0, time: $time);
        }

        $list = $this->times();
        $rows = $list->filter('.ntf-row');
        self::assertCount(3, $rows);
        $fold = $list->filter('.ntf-fold');
        self::assertCount(1, $fold);
        self::assertStringContainsString('John Doe', $fold->filter('.ntf-fold-line')->text());
        self::assertStringContainsString('3 puzzles', $fold->filter('.ntf-fold-line')->text());
        self::assertSame('John Doe: show all 3 puzzles', $fold->filter('button')->attr('aria-label'));
        self::assertSame($fold->filter('.ntf-fold-list')->attr('id'), $fold->filter('button')->attr('aria-controls'));
        self::assertNotNull($fold->filter('.ntf-fold-list')->attr('hidden'));

        // Opened, each has its own result, applause and comments
        self::assertCount(3, $fold->filter('.ntf-fold-row'));
        foreach ($john as $time) {
            self::assertCount(1, $fold->filter(".ntf-fold-row a[href=\"/en/result/{$time}\"]"));
            self::assertCount(1, $fold->filter("#sc-notifications-{$time}"));
        }
    }

    public function testFinishesOfTwoDaysAreNotFolded(): void
    {
        foreach ($this->timesOf(PlayerFixture::PLAYER_REGULAR, 4) as $i => $time) {
            $this->add(self::FINISH, minutesAgo: 60 * 24 * ($i % 2), time: $time);
        }

        self::assertCount(0, $this->times()->filter('.ntf-fold'));
    }

    public function testAHiddenPuzzlersAndASecretPuzzlesFinishesAreNeverFolded(): void
    {
        $times = $this->timesOf(PlayerFixture::PLAYER_REGULAR, 3);
        foreach ($times as $time) {
            $this->add(self::FINISH, minutesAgo: 0, time: $time);
        }

        $this->db()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $list = $this->times();
        self::assertCount(0, $list->filter('.ntf-fold'), 'It would say that the three are one person');
        self::assertCount(3, $list->filter('.ntf-row'));

        $this->db()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->db()->executeStatement(
            'UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)",
            ['time' => $times[0]],
        );
        self::assertCount(0, $this->times()->filter('.ntf-fold'), 'Two are left to name');
    }

    public function testTheDropdownSaysHowMuchMoreIsNew(): void
    {
        for ($i = 0; $i < NotificationsDropdownController::SIZE + 14; $i++) {
            $this->add(self::NEWS, minutesAgo: $i);
        }

        $this->add(self::FINISH, minutesAgo: 1);

        $list = $this->dropdown();
        self::assertCount(NotificationsDropdownController::SIZE, $list->filter('.ntf-row'));
        $look = $list->filter('[data-looked-at]');
        self::assertSame('Show all, 14 more new', $look->attr('data-all'));
        $all = $look->attr('data-all-url');
        self::assertNotNull($all);

        // ... and the page shows the same look: all of it still new, though it is read
        self::assertSame(['New for you *', self::LINE], array_keys($this->sections($this->browser->request('GET', $all))));

        // "Show new" goes on with the look, a new opening has nothing new
        self::assertSame('Show all, 14 more new', $this->dropdown('?since=' . $look->attr('data-looked-at'))->filter('[data-looked-at]')->attr('data-all'));
        $this->seenFiveMinutesAgo();
        self::assertSame('Show all', $this->dropdown()->filter('[data-looked-at]')->attr('data-all'));
    }

    /**
     * Heading (* = about something new) => the types of its rows; the line for the times under LINE with its words
     *
     * @return array<string, list<string>|string>
     */
    private function sections(Crawler $list): array
    {
        self::assertResponseIsSuccessful();
        $sections = [];

        foreach ($list->filter('.ntf-section') as $node) {
            $section = new Crawler($node);

            if ($section->filter('.ntf-times-line')->count() === 1) {
                $sections[self::LINE] = $section->filter('.ntf-times-words b')->text();

                continue;
            }

            $heading = $section->filter('.ntf-heading');
            $name = $heading->count() === 0 ? '' : $heading->text() . (str_contains((string) $heading->attr('class'), 'is-new') ? ' *' : '');
            $sections[$name] = $section->filter('.ntf-row')->each(static fn (Crawler $row): string => $row->attr('data-type') ?? self::FINISH);
        }

        return $sections;
    }

    private function seenFiveMinutesAgo(): void
    {
        $this->db()->executeStatement("UPDATE notification SET read_at = read_at - INTERVAL '5 minutes' WHERE player_id = :reader", ['reader' => self::READER]);
    }

    private function dropdown(string $query = ''): Crawler
    {
        $list = $this->browser->request('GET', '/en/notifications-dropdown' . $query, server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown']);
        self::assertResponseIsSuccessful();

        return $list;
    }

    private function times(): Crawler
    {
        $page = $this->browser->request('GET', '/en/notifications/times');
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function page(string $query = ''): Crawler
    {
        $page = $this->browser->request('GET', '/en/notifications' . $query);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function timesOf(string $playerId, int $count): array
    {
        $times = array_values(array_filter($this->db()->fetchFirstColumn(
            'SELECT id FROM puzzle_solving_time WHERE player_id = :player AND team IS NULL ORDER BY id LIMIT ' . $count,
            ['player' => $playerId],
        ), is_string(...)));
        self::assertCount($count, $times);

        return $times;
    }

    private function add(string $type, int $minutesAgo, bool $read = false, null|string $time = null): void
    {
        $this->db()->executeStatement(
            'INSERT INTO notification (id, player_id, type, notified_at, read_at, target_solving_time_id)
            VALUES (:id, :reader, :type, ' . TestClock::SQL_NOW . ' - make_interval(mins => :ago), CASE WHEN :read THEN ' . TestClock::SQL_NOW . " - INTERVAL '10 minutes' END, :time)",
            [
                'id' => Uuid::uuid7()->toString(),
                'reader' => self::READER,
                'type' => $type,
                'ago' => $minutesAgo,
                'read' => $read ? 'true' : 'false',
                'time' => $type === self::FINISH ? ($time ?? $this->timesOf(PlayerFixture::PLAYER_REGULAR, 1)[0]) : null,
            ],
        );
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
