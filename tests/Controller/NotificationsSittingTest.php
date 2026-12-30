<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\NotificationsPage;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The notifications page within one sitting (docs/features/notifications.md "New and seen"): Back, and the bell opened on
 * another tab, find the same lines new and the list as long as it was opened.
 */
final class NotificationsSittingTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string READER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string BELL = '/en/notifications';
    private const string TIMES = '/en/notifications/times';

    private KernelBrowser $browser;
    private int $minute = 0;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
        TestingLogin::asPlayer($this->browser, self::READER);
    }

    public function testWhatWasNewStaysNewUntilNobodyLookedForAWhile(): void
    {
        $this->finishes(2);
        self::assertCount(2, $this->newRows($this->page()));

        $this->minutesLater(20);
        $back = $this->page();
        self::assertCount(2, $this->newRows($back));
        self::assertSame('false', $this->arrived($back));

        // What really came in meanwhile stands on top and is new too, and the bell has nothing left to say
        $this->minutesLater(20);
        $this->finishes(1);
        $back = $this->page();
        self::assertSame([0, 1, 2], $this->newRows($back));
        self::assertSame('true', $this->arrived($back));
        self::assertNotNull($back->filter('[data-notifications-dropdown-target="count"]')->attr('hidden'));
        self::assertSame(0, $this->unread());

        $this->minutesLater(31);
        self::assertCount(0, $this->newRows($this->page()), 'The sitting is over');
    }

    public function testTheListIsAsLongAsItWasOpened(): void
    {
        $this->finishes(65);
        $more = $this->page()->filter('.ntf-page-more a')->attr('href');
        self::assertNotNull($more);
        $this->more(NotificationsPage::PAGE_SIZE, $more);

        $this->minutesLater(5);
        $back = $this->page();
        self::assertCount(60, $back->filter('.ntf-row'));
        self::assertCount(1, $back->filter('turbo-frame#notifications-from-60'));

        // One came in: the last line that was there is still there
        $this->finishes(1);
        self::assertCount(61, $this->page()->filter('.ntf-row'));
        self::assertCount(61, $this->page()->filter('.ntf-row'));
    }

    public function testEachOfTheTwoListsHasItsOwnLengthInOneSitting(): void
    {
        $this->add(65, NotificationType::UnlistedPuzzlesFound->value);
        $this->finishes(65);
        $this->page(self::BELL);
        $this->more(NotificationsPage::PAGE_SIZE, self::BELL . '?offset=30&since=' . TestClock::now()->getTimestamp());

        self::assertCount(60, $this->page(self::BELL)->filter('.ntf-row'));
        self::assertCount(30, $this->newRows($this->page()), 'Read with the bell, new all the same');
    }

    public function testTheLineHasItsDotUntilItsListWasOpened(): void
    {
        $this->finishes(2);
        self::assertCount(1, $this->page(self::BELL)->filter('.ntf-times-line.is-new'));

        $this->minutesLater(5);
        self::assertCount(1, $this->page(self::BELL)->filter('.ntf-times-line.is-new'), 'Still not opened');
        $this->page();
        $line = $this->page(self::BELL)->filter('.ntf-times-line');
        self::assertStringContainsString('2 new times', $line->text());
        self::assertStringNotContainsString('is-new', (string) $line->attr('class'));

        $this->minutesLater(5);
        $this->finishes(1);
        $line = $this->page(self::BELL)->filter('.ntf-times-line.is-new');
        self::assertCount(1, $line, 'Another one came in');
        self::assertStringContainsString('3 new times', $line->text());
    }

    public function testAPrefetchIsNoLook(): void
    {
        $this->finishes(1);
        self::assertCount(1, $this->newRows($this->page()));

        $this->minutesLater(20);
        $this->browser->request('GET', self::TIMES, server: ['HTTP_X_SEC_PURPOSE' => 'prefetch']);
        self::assertResponseIsSuccessful();

        $this->minutesLater(20);
        self::assertCount(0, $this->newRows($this->page()), 'Nobody looked for 40 minutes');
    }

    /** What notifications_place_controller.js holds on to - its own test writes the rows by hand */
    public function testEveryRowSaysWhichNotificationItIs(): void
    {
        foreach ($this->db()->fetchFirstColumn('SELECT id FROM puzzle_solving_time WHERE player_id = :player AND team IS NULL ORDER BY id LIMIT 3', ['player' => PlayerFixture::PLAYER_REGULAR]) as $time) {
            $this->db()->executeStatement(
                "INSERT INTO notification (id, player_id, type, notified_at, target_solving_time_id) VALUES (gen_uuid_v7(), :reader, 'SubscribedPlayerAddedTime', " . TestClock::SQL_NOW . ', :time)',
                ['reader' => self::READER, 'time' => $time],
            );
        }

        $fold = $this->page()->filter('[data-controller="notifications-place"] li.ntf-row.ntf-fold[data-ntf]');
        self::assertCount(1, $fold);
        self::assertCount(1, $fold->filter('[data-notification-fold-target="toggle"][aria-expanded="false"]'));
        $ids = $fold->filter('[data-notification-fold-target="list"][hidden] [data-ntf]')->each(static fn (Crawler $row): string => (string) $row->attr('data-ntf'));
        self::assertEqualsCanonicalizing($this->db()->fetchFirstColumn('SELECT id FROM notification WHERE player_id = :reader', ['reader' => self::READER]), $ids);
        self::assertContains($fold->attr('data-ntf'), $ids);

        $this->add(1, NotificationType::UnlistedPuzzlesFound->value);
        self::assertCount(1, $this->page(self::BELL)->filter('[data-controller="notifications-place"] .ntf-row[data-ntf]'));
    }

    public function testAnotherDeviceHasASittingOfItsOwn(): void
    {
        $this->finishes(1);
        self::assertCount(1, $this->newRows($this->page()));

        $this->minutesLater(1);
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, self::READER);
        self::assertCount(0, $this->newRows($this->page()));
    }

    /** Back may bring up to 200 rows in one answer: more rows, never more statements */
    public function testALongListCostsAsManyStatementsAsAShortOne(): void
    {
        $this->finishes(KeptRows::UP_TO + 10);
        $since = $this->page()->filter('[data-notifications-place-since-value]')->attr('data-notifications-place-since-value');
        $statements = [];

        foreach ([50, KeptRows::UP_TO] as $rows) {
            $from = $rows - NotificationsPage::PAGE_SIZE;
            $this->more($from, self::TIMES . "?offset={$from}&since={$since}");
            $this->startCountingQueries($this->browser);
            self::assertCount($rows, $this->page()->filter('.ntf-row'));
            $statements[$rows] = $this->queryCount($this->browser);
        }

        self::assertSame($statements[50], $statements[KeptRows::UP_TO]);
    }

    private function page(string $address = self::TIMES): Crawler
    {
        $page = $this->browser->request('GET', $address);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function more(int $from, string $address): void
    {
        $this->browser->request('GET', $address, server: ['HTTP_TURBO_FRAME' => "notifications-from-{$from}"]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return list<int> which rows of the page are marked as new
     */
    private function newRows(Crawler $page): array
    {
        return array_keys(array_filter($page->filter('.ntf-row')->each(static fn (Crawler $row): bool => $row->attr('data-new') !== null)));
    }

    private function arrived(Crawler $page): null|string
    {
        return $page->filter('[data-controller="notifications-place"]')->attr('data-notifications-place-arrived-value');
    }

    private function minutesLater(int $minutes): void
    {
        // The suite's clock is a mock: nobody waits
        self::getContainer()->get(ClockInterface::class)->sleep($minutes * 60);
        $this->minute += $minutes;
    }

    /**
     * Unread ones, one a day so none are folded, the newest of now - results of as many players as there are
     */
    private function finishes(int $count): void
    {
        $this->add($count, NotificationType::SubscribedPlayerAddedTime->value);
    }

    private function add(int $count, string $type): void
    {
        $this->db()->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at, target_solving_time_id)
            SELECT gen_uuid_v7(), CAST(:reader AS UUID), :type, " . TestClock::SQL_NOW . " + make_interval(mins => :minute, days => -n),
                CASE WHEN :type = 'SubscribedPlayerAddedTime' THEN times.ids[1 + n % cardinality(times.ids)] END
            FROM generate_series(0, :last) n, (SELECT ARRAY_AGG(id ORDER BY id) AS ids FROM puzzle_solving_time WHERE team IS NULL) times",
            ['reader' => self::READER, 'type' => $type, 'minute' => $this->minute, 'last' => $count - 1],
        );
    }

    private function unread(): int
    {
        $unread = $this->db()->fetchOne('SELECT COUNT(*) FROM notification WHERE player_id = :reader AND read_at IS NULL', ['reader' => self::READER]);
        self::assertIsInt($unread);

        return $unread;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
