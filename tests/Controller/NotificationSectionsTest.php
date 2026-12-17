<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\NotificationsController;
use SpeedPuzzling\Web\Controller\NotificationsDropdownController;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The notifications list under its headings (docs/features/notifications.md "The headings", "Folding", "The page"): news
 * about the reader on top - new or of today -, then new finishes, then the rest by days; one puzzler's three finishes of
 * a day are one row, never a Hidden Puzzler's nor a secret puzzle's; "About you" leaves the finishes out.
 */
final class NotificationSectionsTest extends WebTestCase
{
    private const string READER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string FINISH = NotificationType::SubscribedPlayerAddedTime->value;
    private const string NEWS = NotificationType::UnlistedPuzzlesFound->value;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
        TestingLogin::asPlayer($this->browser, self::READER);
    }

    public function testNewsAboutTheReaderIsOnTopThenNewFinishesThenTheDays(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 40);
        $this->add(self::FINISH, minutesAgo: 60 * 24 * 3, read: true);
        $this->add(self::FINISH, minutesAgo: 60 * 24 * 30, read: true);
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 31, read: true);

        self::assertSame([
            'New for you *' => [self::NEWS],
            'New finishes *' => [self::FINISH],
            'This week' => [self::FINISH],
            'Earlier' => [self::FINISH, self::NEWS],
        ], $this->sections($this->dropdown()));

        // Everything was seen: today's finish is today's, last month's news goes to its days
        $this->seenFiveMinutesAgo();
        self::assertSame([
            'Today' => [self::FINISH],
            'This week' => [self::FINISH],
            'Earlier' => [self::FINISH, self::NEWS, self::NEWS],
        ], $this->sections($this->page()));
    }

    public function testTodaysNewsKeepsItsPlaceAfterItWasSeen(): void
    {
        $this->add(self::NEWS, minutesAgo: 0, read: true);
        $this->add(self::FINISH, minutesAgo: 0, read: true);

        self::assertSame(['For you' => [self::NEWS], 'Today' => [self::FINISH]], $this->sections($this->page()));
        self::assertSame(['Today' => [self::NEWS]], $this->sections($this->page('?filter=you')), 'Everything is for you there');
    }

    public function testNewsComesBeforeFinishesWhateverTheirNumber(): void
    {
        for ($i = 0; $i <= NotificationsController::PAGE_SIZE; $i++) {
            $this->add(self::FINISH, minutesAgo: 60 * 24 * $i);
        }
        $this->add(self::NEWS, minutesAgo: 60 * 24 * 60);

        $page = $this->page();
        self::assertSame('New for you *', array_key_first($this->sections($page)));

        // "Show more" goes on in the section of the page before - no second heading over it
        $more = $page->filter('.ntf-page-more a')->attr('href');
        self::assertNotNull($more);
        $next = $this->browser->request('GET', $more, server: ['HTTP_TURBO_FRAME' => 'notifications-from-' . NotificationsController::PAGE_SIZE]);
        self::assertSame(['' => [self::FINISH, self::FINISH]], $this->sections($next));
        self::assertCount(1, $next->filter('.ntf-section.is-continued'));
    }

    public function testShowMoreGoesOnInTheSameOrderHoursLater(): void
    {
        for ($i = 0; $i <= NotificationsController::PAGE_SIZE; $i++) {
            $this->add(self::FINISH, minutesAgo: 60 * 24 * ($i + 2));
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
            '/en/notifications?offset=' . NotificationsController::PAGE_SIZE . '&since=' . $look->getTimestamp(),
            server: ['HTTP_TURBO_FRAME' => 'notifications-from-' . NotificationsController::PAGE_SIZE],
        );

        // The page before had both news and 28 of the 31 finishes
        self::assertSame(['' => [self::FINISH, self::FINISH, self::FINISH]], $this->sections($next));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideNewsOfTheDay(): iterable
    {
        yield 'as many as are shown' => [NotificationsDropdownController::SIZE];
        yield 'more than are read' => [NotificationsDropdownController::READ + 1];
    }

    #[DataProvider('provideNewsOfTheDay')]
    public function testTheDotNeverOpensAListWithoutANewFinish(int $news): void
    {
        for ($i = 0; $i < $news; $i++) {
            $this->add(self::NEWS, minutesAgo: 0, read: true);
        }
        $this->add(self::FINISH, minutesAgo: 1);

        $sections = $this->sections($this->dropdown());
        self::assertSame(['For you', 'New finishes *'], array_keys($sections));
        self::assertCount(NotificationsDropdownController::SIZE - 1, $sections['For you']);
    }

    /**
     * The last row that was read is older news about the reader: the new finishes are in the list already (2026-12-17,
     * every new finish was there twice)
     */
    public function testANewFinishIsThereOnceWhenOlderNewsEndsTheList(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        for ($day = 1; $day <= NotificationsDropdownController::READ - 2; $day++) {
            $this->add(self::FINISH, minutesAgo: 60 * 24 * $day, read: true);
        }
        $this->add(self::NEWS, minutesAgo: 60 * 24 * NotificationsDropdownController::READ, read: true);

        self::assertSame([self::FINISH], $this->sections($this->dropdown())['New finishes *'] ?? null);
    }

    public function testTheChipSaysThatMoreOfItIsNewThanThePageHolds(): void
    {
        for ($i = 0; $i <= NotificationsController::PAGE_SIZE; $i++) {
            $this->add(self::NEWS, minutesAgo: $i);
        }

        self::assertStringStartsWith(NotificationsController::PAGE_SIZE . '+', $this->page()->filter('.ntf-chip-count')->text());
    }

    public function testAboutYouLeavesTheFinishesUnread(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        $this->add(self::NEWS, minutesAgo: 2);

        $you = $this->page('?filter=you');
        self::assertNotNull($you->filter('#notifications-unread-count')->attr('data-finishes'), 'The dot stays');
        self::assertSame('0', $you->filter('#notifications-unread-count')->attr('value'));
        self::assertSame(
            [self::FINISH],
            $this->db()->fetchFirstColumn('SELECT type FROM notification WHERE player_id = :reader AND read_at IS NULL', ['reader' => self::READER]),
        );
    }

    public function testThreeFinishesOfOneDayAreOneRowAndTwoStayTwo(): void
    {
        $john = $this->timesOf(PlayerFixture::PLAYER_REGULAR, 3);
        $sarah = $this->timesOf(PlayerFixture::PLAYER_WITH_STRIPE, 2);
        foreach ([...$john, ...$sarah] as $time) {
            $this->add(self::FINISH, minutesAgo: 0, time: $time);
        }

        $list = $this->dropdown();
        $rows = $list->filter('.ntf-row');
        self::assertCount(3, $rows);
        $fold = $list->filter('.ntf-fold');
        self::assertCount(1, $fold);
        self::assertStringContainsString('John Doe', $fold->filter('.ntf-line')->text());
        self::assertStringContainsString('3 puzzles', $fold->filter('.ntf-line')->text());
        self::assertSame('John Doe: show all 3 puzzles', $fold->filter('button')->attr('aria-label'));
        self::assertSame($fold->filter('.ntf-fold-list')->attr('id'), $fold->filter('button')->attr('aria-controls'));
        self::assertNotNull($fold->filter('.ntf-fold-list')->attr('hidden'));

        // Opened, each has its own result, applause and comments
        self::assertCount(3, $fold->filter('.ntf-fold-row'));
        foreach ($john as $time) {
            self::assertCount(1, $fold->filter(".ntf-fold-row a[href=\"/en/result/{$time}\"]"));
            self::assertCount(1, $fold->filter("#sc-bell-{$time}"));
        }
    }

    public function testFinishesOfTwoDaysAreNotFolded(): void
    {
        foreach ($this->timesOf(PlayerFixture::PLAYER_REGULAR, 4) as $i => $time) {
            $this->add(self::FINISH, minutesAgo: 60 * 24 * ($i % 2), time: $time);
        }

        self::assertCount(0, $this->dropdown()->filter('.ntf-fold'));
    }

    public function testAHiddenPuzzlersAndASecretPuzzlesFinishesAreNeverFolded(): void
    {
        $times = $this->timesOf(PlayerFixture::PLAYER_REGULAR, 3);
        foreach ($times as $time) {
            $this->add(self::FINISH, minutesAgo: 0, time: $time);
        }

        $this->db()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $list = $this->dropdown();
        self::assertCount(0, $list->filter('.ntf-fold'), 'It would say that the three are one person');
        self::assertCount(3, $list->filter('.ntf-row'));

        $this->db()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->db()->executeStatement(
            'UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)",
            ['time' => $times[0]],
        );
        self::assertCount(0, $this->dropdown()->filter('.ntf-fold'), 'Two are left to name');
    }

    public function testTheDropdownSaysHowMuchMoreIsNew(): void
    {
        for ($i = 0; $i < NotificationsDropdownController::SIZE + 14; $i++) {
            $this->add(self::NEWS, minutesAgo: $i);
        }

        $list = $this->dropdown();
        self::assertCount(NotificationsDropdownController::SIZE, $list->filter('.ntf-row'));
        $look = $list->filter('[data-looked-at]');
        self::assertSame('Show all, 14 more new', $look->attr('data-all'));
        $all = $look->attr('data-all-url');
        self::assertNotNull($all);

        // ... and the page shows the same look: all of it still new, though it is read
        self::assertSame(['New for you *'], array_keys($this->sections($this->browser->request('GET', $all))));

        // "Show new" goes on with the look, a new opening has nothing new
        self::assertSame('Show all, 14 more new', $this->dropdown('?since=' . $look->attr('data-looked-at'))->filter('[data-looked-at]')->attr('data-all'));
        $this->seenFiveMinutesAgo();
        self::assertSame('Show all', $this->dropdown()->filter('[data-looked-at]')->attr('data-all'));
    }

    public function testAboutYouLeavesTheFinishesOutAndKeepsTheLook(): void
    {
        $this->add(self::FINISH, minutesAgo: 1);
        $this->add(self::NEWS, minutesAgo: 2);

        $all = $this->page();
        self::assertSame(['All', 'About you'], $all->filter('.ntf-filter .hf-chip > span:first-of-type')->each(static fn (Crawler $chip): string => $chip->text()));
        self::assertSame('All', $all->filter('.ntf-filter [aria-current="page"]')->text());
        $chip = $all->filter('.ntf-filter .hf-chip')->last();
        self::assertSame('1', trim($chip->filter('.ntf-chip-count')->getNode(0)->firstChild->textContent ?? ''));

        $you = $this->browser->request('GET', (string) $chip->attr('href'));
        self::assertSame(['New for you *' => [self::NEWS]], $this->sections($you), 'Still new: the same look');
        self::assertStringStartsWith('About you', $you->filter('.ntf-filter [aria-current="page"]')->text());

        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader AND type = :news', ['reader' => self::READER, 'news' => self::NEWS]);
        $nothing = $this->page('?filter=you');
        self::assertCount(1, $nothing->filter('[data-testid="notifications-empty-filter"]'));
        self::assertCount(2, $nothing->filter('.ntf-filter .hf-chip'), 'The way back');

        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
        self::assertCount(0, $this->page()->filter('.ntf-filter'), 'Nothing to filter');
    }

    /**
     * Heading (* = about something new) => the types of its rows
     *
     * @return array<string, list<string>>
     */
    private function sections(Crawler $list): array
    {
        self::assertResponseIsSuccessful();
        $sections = [];

        foreach ($list->filter('.ntf-section') as $node) {
            $section = new Crawler($node);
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
