<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\NotificationsController;
use SpeedPuzzling\Web\Controller\NotificationsDropdownController;
use SpeedPuzzling\Web\Events\GroupSolvingTimeEdited;
use SpeedPuzzling\Web\MessageHandler\NotifyWhenGroupSolvingTimeEdited;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class NotificationsControllerTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string BADGE = 'a[href="/en/notifications"] .navbar-tool-label';

    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/notifications');
        $this->assertResponseRedirects();
    }

    public function testAGuestHasNoBell(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/marketplace');
        $this->assertResponseIsSuccessful();

        // No notifications to have - no bell with a "0"
        self::assertSelectorNotExists('header .ci-bell');
        self::assertSelectorNotExists(self::BADGE);
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/notifications');
        $this->assertResponseIsSuccessful();
        // ⚙ to Notification settings (mute a type without hiding the feature, this phone, e-mails)
        self::assertSame('/en/notification-settings', $crawler->filter('[data-testid="notifications-settings-link"]')->attr('href'));
    }

    /**
     * The page marks every notification read, so the layout's bell badge shows 0 there. The
     * layout used to count the unread notifications again to get that 0 - a second, identical
     * COUNT query on every visit.
     */
    public function testBellBadgeReusesTheCountOfThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $unread = (string) $this->unreadCount($connection);
        self::assertNotSame('0', $unread, 'The player needs unread notifications');

        // Other pages count on their own
        $crawler = $browser->request('GET', '/en/marketplace');
        $this->assertResponseIsSuccessful();
        self::assertSame($unread, $crawler->filter(self::BADGE)->text());
        self::assertNull($crawler->filter(self::BADGE)->attr('hidden'));

        // Unread ones get marked read on the page - the bell's count is 0, and no badge shows (hidden, the stream may fill it)
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/notifications');
        $this->assertResponseIsSuccessful();
        self::assertSame('0', $crawler->filter(self::BADGE)->text());
        self::assertNotNull($crawler->filter(self::BADGE)->attr('hidden'));
        self::assertSame(1, $this->unreadCountQueries($browser));
        self::assertSame(0, $this->unreadCount($connection));

        // Nothing unread any more: still 0 from a single query
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/notifications');
        $this->assertResponseIsSuccessful();
        self::assertSame('0', $crawler->filter(self::BADGE)->text());
        self::assertSame(1, $this->unreadCountQueries($browser));
    }

    private function unreadCount(Connection $connection): int
    {
        /** @var int|string $count */
        $count = $connection->fetchOne(
            'SELECT COUNT(*) FROM notification WHERE player_id = :playerId AND read_at IS NULL',
            ['playerId' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        return (int) $count;
    }

    private function unreadCountQueries(KernelBrowser $browser): int
    {
        $profile = $browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);

        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        /** @var array<string, list<array{sql: string}>> $queriesByConnection */
        $queriesByConnection = $collector->getQueries();
        $count = 0;

        foreach ($queriesByConnection as $queries) {
            foreach ($queries as $query) {
                // GetNotifications::countUnreadForPlayer() - COUNT(*), answered by an index-only scan
                if (str_contains($query['sql'], 'FROM notification') && str_contains($query['sql'], 'COUNT(*)')) {
                    $count++;
                }
            }
        }

        return $count;
    }

    public function testGroupTimeEditIsShownWithTheEditorsName(): void
    {
        $browser = self::createClient();

        // UserBlockFixture has PLAYER_REGULAR blocking the partner, who would then hear nothing of the edit
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM user_block');

        // TIME_12: tracked by PLAYER_REGULAR, edited by the partner PLAYER_PRIVATE (Jane Smith)
        /** @var NotifyWhenGroupSolvingTimeEdited $handler */
        $handler = self::getContainer()->get(NotifyWhenGroupSolvingTimeEdited::class);
        $handler(new GroupSolvingTimeEdited(
            Uuid::fromString(PuzzleSolvingTimeFixture::TIME_12),
            Uuid::fromString(PlayerFixture::PLAYER_PRIVATE),
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE],
        ));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/notifications');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('edited your shared result for', $content);
        self::assertStringContainsString('Jane Smith', $content);
    }

    public function testAnEditorWithoutANameIsShownByTheirCode(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM user_block');
        // PLAYER_PRIVATE (code "player2") without a name - the bell names them "#PLAYER2", not the bare code
        $database->executeStatement('UPDATE player SET name = NULL, country = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);

        /** @var NotifyWhenGroupSolvingTimeEdited $handler */
        $handler = self::getContainer()->get(NotifyWhenGroupSolvingTimeEdited::class);
        $handler(new GroupSolvingTimeEdited(
            Uuid::fromString(PuzzleSolvingTimeFixture::TIME_12),
            Uuid::fromString(PlayerFixture::PLAYER_PRIVATE),
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE],
        ));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/notifications');

        $this->assertResponseIsSuccessful();
        $row = $crawler->filter('.ntf-row')->reduce(static fn ($node): bool => str_contains($node->text(), 'edited your shared result for'));
        self::assertCount(1, $row);
        self::assertStringContainsString('#PLAYER2', $row->text());
        self::assertStringNotContainsString('player2 ', $row->text());
        // The initial in place of an avatar is the code's first letter, not the hash
        self::assertSame('P', trim($row->filter('.lb-avatar-initial')->text()));
    }

    public function testAConversationRequestFromABlankNameIsShownByTheirCode(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM user_block');
        // PLAYER_WITH_STRIPE (code "player4") with a legacy blank name asks PLAYER_REGULAR in CONVERSATION_PENDING
        $database->executeStatement("UPDATE player SET name = '  ', country = NULL WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->executeStatement(
            "INSERT INTO notification (id, type, notified_at, player_id, target_conversation_id) VALUES (:id, 'NewConversationRequest', " . TestClock::SQL_NOW . ", :player, :conversation)",
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'conversation' => ConversationFixture::CONVERSATION_PENDING],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/notifications');

        $this->assertResponseIsSuccessful();
        $row = $crawler->filter('[data-type="NewConversationRequest"]');
        self::assertCount(1, $row);
        self::assertSame('/en/messages/' . ConversationFixture::CONVERSATION_PENDING, $row->filter('a[data-row-link-target="link"]')->attr('href'));
        self::assertSame('#PLAYER4', trim($row->filter('.ntf-person')->text()));
        // The initial in place of the avatar is the code's first letter, not the hash
        self::assertSame('P', trim($row->filter('.lb-avatar-initial')->text()));
    }

    public function testThePageShowsOnePageAndShowMoreLoadsTheNextIntoItsFrame(): void
    {
        $browser = self::createClient();
        $this->addNotifications($browser, PlayerFixture::PLAYER_WITH_FAVORITES, NotificationsController::PAGE_SIZE + 5);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertCount(NotificationsController::PAGE_SIZE, $crawler->filter('.ntf-page > .ntf-row'));
        $frameId = 'notifications-from-' . NotificationsController::PAGE_SIZE;
        self::assertCount(1, $crawler->filter("turbo-frame#{$frameId}"));
        self::assertSame(0, $this->unreadCount($browser->getContainer()->get(Connection::class)));

        $crawler = $browser->request('GET', '/en/notifications?offset=' . NotificationsController::PAGE_SIZE, server: ['HTTP_TURBO_FRAME' => $frameId]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter("turbo-frame#{$frameId}"));
        self::assertGreaterThanOrEqual(5, $crawler->filter('.ntf-row')->count());
        self::assertStringNotContainsString('<html', (string) $browser->getResponse()->getContent());
    }

    public function testTheDropdownShowsTheNewestAndMarksThemRead(): void
    {
        $browser = self::createClient();
        $this->addNotifications($browser, PlayerFixture::PLAYER_WITH_FAVORITES, NotificationsDropdownController::SIZE + 3);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertGreaterThan(0, $this->unreadCount($browser->getContainer()->get(Connection::class)));

        $crawler = $browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#notifications-dropdown'));
        self::assertCount(NotificationsDropdownController::SIZE, $crawler->filter('.ntf-row'));
        self::assertCount(NotificationsDropdownController::SIZE, $crawler->filter('.ntf-row.is-new'));
        self::assertSame(0, $this->unreadCount($browser->getContainer()->get(Connection::class)));
    }

    /**
     * "New and seen" (docs/features/notifications.md): what was new stays marked within the same look (`since`), a new
     * opening marks nothing it has shown before
     */
    public function testWhatIsNewStaysMarkedWithinOneLookOnly(): void
    {
        $browser = self::createClient();
        $this->addNotifications($browser, PlayerFixture::PLAYER_WITH_FAVORITES, NotificationsController::PAGE_SIZE + 5);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $frame = ['HTTP_TURBO_FRAME' => 'notifications-dropdown'];

        $opened = $browser->request('GET', '/en/notifications-dropdown', server: $frame);
        $since = $opened->filter('[data-looked-at]')->attr('data-looked-at');
        self::assertCount(NotificationsDropdownController::SIZE, $opened->filter('.ntf-row[data-new]'));

        $showNew = $browser->request('GET', '/en/notifications-dropdown?since=' . $since, server: $frame);
        self::assertSame($since, $showNew->filter('[data-looked-at]')->attr('data-looked-at'));
        self::assertCount(NotificationsDropdownController::SIZE, $showNew->filter('.ntf-row[data-new]'));

        $this->rememberAsReadBefore($browser, 5);
        self::assertCount(0, $browser->request('GET', '/en/notifications-dropdown', server: $frame)->filter('.ntf-row[data-new]'), 'Opened again: all seen');
        self::assertCount(0, $browser->request('GET', '/en/notifications-dropdown?since=1', server: $frame)->filter('.ntf-row[data-new]'), 'A look hours ago is over');
    }

    public function testShowMoreKeepsTheMarksOfTheVisit(): void
    {
        $browser = self::createClient();
        $this->addNotifications($browser, PlayerFixture::PLAYER_WITH_FAVORITES, NotificationsController::PAGE_SIZE + 5);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $page = $browser->request('GET', '/en/notifications');
        $frameId = 'notifications-from-' . NotificationsController::PAGE_SIZE;
        $more = $page->filter("turbo-frame#{$frameId} a")->attr('href');
        self::assertNotNull($more);
        self::assertStringContainsString('since=', $more);

        $crawler = $browser->request('GET', $more, server: ['HTTP_TURBO_FRAME' => $frameId]);
        self::assertGreaterThanOrEqual(5, $crawler->filter('.ntf-row[data-new]')->count());
    }

    /**
     * A prefetch or prerender (docs/features/mobile-apps/native-chrome.md "Considered and not done") is nobody looking:
     * the page and the dropdown answer as usual, nothing is marked read and the bell keeps its count
     *
     * @return iterable<string, array{string, string}>
     */
    public static function providePrefetchHeaders(): iterable
    {
        yield 'Sec-Purpose (browsers, speculation rules)' => ['HTTP_SEC_PURPOSE', 'prefetch'];
        yield 'Sec-Purpose prerender' => ['HTTP_SEC_PURPOSE', 'prefetch;prerender'];
        yield 'X-Sec-Purpose (Turbo)' => ['HTTP_X_SEC_PURPOSE', 'prefetch'];
        yield 'Purpose (older browsers)' => ['HTTP_PURPOSE', 'prefetch'];
        yield 'X-Purpose: preview (old Safari Top Sites)' => ['HTTP_X_PURPOSE', 'preview'];
        yield 'Purpose: preview' => ['HTTP_PURPOSE', 'preview'];
        yield 'an app\'s HTTP client repeating an interrupted load' => ['HTTP_USER_AGENT', 'okhttp/5.3.2'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providePrefetchHeaders')]
    public function testAPrefetchOfThePageOrTheDropdownMarksNothingRead(string $header, string $value): void
    {
        $browser = self::createClient();
        $this->addNotifications($browser, PlayerFixture::PLAYER_WITH_FAVORITES, 3);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $connection = $browser->getContainer()->get(Connection::class);
        $unread = $this->unreadCount($connection);
        self::assertGreaterThan(0, $unread);

        $crawler = $browser->request('GET', '/en/notifications', server: [$header => $value]);
        self::assertResponseIsSuccessful();
        self::assertSame($unread, $this->unreadCount($connection));
        self::assertSame((string) $unread, $crawler->filter(self::BADGE)->text());

        $browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown', $header => $value]);
        self::assertResponseIsSuccessful();
        self::assertSame($unread, $this->unreadCount($connection));

        // The visit itself still marks them
        $browser->request('GET', '/en/notifications');
        self::assertSame(0, $this->unreadCount($connection));
    }

    public function testTheBellShows99PlusFromTheCapOn(): void
    {
        $browser = self::createClient();
        $this->addNotifications($browser, PlayerFixture::PLAYER_WITH_FAVORITES, 120);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/marketplace');

        self::assertResponseIsSuccessful();
        self::assertSame('99+', $crawler->filter(self::BADGE)->text());
    }

    public function testTheDropdownOutsideItsFrameGoesToThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/en/notifications-dropdown');

        self::assertResponseRedirects('/en/notifications');
    }

    public function testTheBellOpensTheDropdown(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/hub');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller="notifications-dropdown"] turbo-frame#notifications-dropdown'));
        self::assertCount(1, $crawler->filter('.notifications-dropdown a[href="/en/notifications"]'));

        // Every target and action the controller needs, wired once - it adds its own listeners
        $bell = $crawler->filter('[data-controller="notifications-dropdown"]');
        self::assertSame('/en/notifications-dropdown', $bell->attr('data-notifications-dropdown-src-value'));
        foreach (['frame', 'count', 'box', 'toggle', 'unread', 'fresh', 'failed'] as $target) {
            self::assertCount(1, $bell->filter("[data-notifications-dropdown-target=\"{$target}\"]"), $target);
        }
        self::assertSame(
            ['notifications-dropdown#showNew', 'notifications-dropdown#close', 'notifications-dropdown#load'],
            $bell->filter('[data-action]')->extract(['data-action']),
        );

        // A web page shown again asks for the count (a push can be missed); the apps' top bar asks for its own
        $counts = $bell->attr('data-notifications-dropdown-counts-url-value');
        self::assertSame('/native/unread-counts', $counts);
        $browser->request('GET', $counts);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('notifications', (array) json_decode((string) $browser->getResponse()->getContent(), true));

        $app = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.0 Hotwire Native iOS; Turbo Native iOS;']);
        self::assertNull($app->filter('[data-controller="notifications-dropdown"]')->attr('data-notifications-dropdown-counts-url-value'));
    }

    private function rememberAsReadBefore(KernelBrowser $browser, int $minutes): void
    {
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE notification SET read_at = read_at - make_interval(mins => :minutes) WHERE player_id = :player',
            ['minutes' => $minutes, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
    }

    private function addNotifications(KernelBrowser $browser, string $playerId, int $count): void
    {
        $database = $browser->getContainer()->get(Connection::class);
        $solvingTimeIds = $database->fetchFirstColumn('SELECT id FROM puzzle_solving_time WHERE team IS NULL ORDER BY id LIMIT 5');

        for ($i = 0; $i < $count; $i++) {
            $database->executeStatement(
                "INSERT INTO notification (id, player_id, type, notified_at, target_solving_time_id) VALUES (:id, :player, 'SubscribedPlayerAddedTime', " . TestClock::SQL_NOW . " + make_interval(mins => :minutes), :time)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'minutes' => $i + 1, 'time' => $solvingTimeIds[$i % count($solvingTimeIds)]],
            );
        }
    }
}
