<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\NotificationCounts;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\PublishNotificationCounts;
use SpeedPuzzling\Web\MessageHandler\PublishNotificationCountsHandler;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\MercureNotifier;
use SpeedPuzzling\Web\Services\MessengerMiddleware\PublishNotificationCountsMiddleware;
use SpeedPuzzling\Web\Services\MessengerMiddleware\TransactionMiddleware;
use SpeedPuzzling\Web\Services\NotificationCounts\NotificationCountChanges;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mercure\Update;

/**
 * The live bell (docs/features/notifications.md "Live badge"): a new comment or applause row and a mark-read each
 * publish exactly one update, to the reader's own topic, carrying the count their badge shows (the reader's own
 * blocks, never the requester's); nothing for a write that rolled back; a time's followers go to the worker; a hub that
 * is down breaks nothing; only a signed-in viewer's page subscribes, to their own topic only.
 */
final class LiveBellTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo result - public owner. The owner holds unread fixture rows, among them times of
    // PLAYER_REGULAR and PLAYER_WITH_STRIPE (NotificationFixture)
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;

    // The owner's badge before the test acts
    private int $before;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        $this->browser = self::createClient();
        self::getContainer()->get('limiter.reaction_notify_per_reactor')->create(strtolower(PlayerFixture::PLAYER_REGULAR) . '|' . self::TIME)->reset();
        $this->before = $this->badgeAs(self::OWNER);
        self::assertGreaterThan(0, $this->before);
        self::assertLessThan(GetNotifications::BADGE_CAP - 1, $this->before);
    }

    protected function tearDown(): void
    {
        self::hub()->failWith(null);
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testANewCommentPublishesTheOwnersCountOnce(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Lovely picture');
        self::assertResponseIsSuccessful();

        self::assertSame([self::OWNER], $this->publishedReaders());
        self::assertSame($this->before + 1, $this->publishedCount(self::OWNER));
        self::assertSame($this->before + 1, $this->badgeAs(self::OWNER));
    }

    public function testApplausePublishesTheOwnersCountOnce(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', '/en/result/' . self::TIME . '/react', [
            '_token' => 'csrf-token',
            'kind' => 'applause',
            'on' => '1',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();

        self::assertSame([self::OWNER], $this->publishedReaders());
        self::assertSame($this->before + 1, $this->publishedCount(self::OWNER));
        self::assertSame($this->before + 1, $this->badgeAs(self::OWNER));
    }

    public function testOpeningTheDropdownPublishesZeroToTheReader(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown']);
        self::assertResponseIsSuccessful();

        self::assertSame([self::OWNER], $this->publishedReaders());
        self::assertSame(0, $this->publishedCount(self::OWNER));
        self::assertSame(0, $this->badgeAs(self::OWNER));

        // Nothing unread any more: opening it again marks nothing and publishes nothing
        $this->browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown']);
        self::assertSame([], $this->publishedReaders());
    }

    public function testTheThreadsSeenBeaconPublishesTheReadersCount(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Seen later');

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('POST', '/en/result/' . self::TIME . '/comments/seen', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([self::OWNER], $this->publishedReaders());
        self::assertSame($this->before, $this->publishedCount(self::OWNER), 'the comment row is read, the fixture rows stay');
    }

    public function testTheCountIsTheReadersOwnNeverTheRequesters(): void
    {
        $container = self::getContainer();
        $getNotifications = $container->get(GetNotifications::class);

        // The reader blocks the player of some of their unread rows: their own badge leaves them out
        $this->block(self::OWNER, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame($this->before, $getNotifications->countUnreadForPlayer(self::OWNER), 'no viewer hides nobody');
        $ownPage = $this->badgeAs(self::OWNER);
        self::assertLessThan($this->before, $ownPage, 'the reader\'s own page leaves the blocked player out');
        self::assertSame($ownPage, $getNotifications->countUnreadForReader(self::OWNER), 'a worker has no viewer - the same');

        // The requester (somebody commenting) blocks the player of the reader's other rows: the reader's count keeps them
        $this->block(PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR);
        TestingViewer::signIn($container, PlayerFixture::PLAYER_ADMIN);
        self::assertLessThan($ownPage, $getNotifications->countUnreadForPlayer(self::OWNER), 'the viewer\'s blocks - the wrong count');
        self::assertSame($ownPage, $getNotifications->countUnreadForReader(self::OWNER), 'the reader\'s own blocks only');
        TestingViewer::signOut($container);
    }

    public function testAPairTimeOfABlockedMemberStaysCountedOnlyWhenTheReaderTookPart(): void
    {
        $getNotifications = self::getContainer()->get(GetNotifications::class);
        $this->block(self::OWNER, PlayerFixture::PLAYER_WITH_STRIPE);

        // TIME_01 (a row of the owner's) as a pair of the owner and the blocked player: it stays
        $this->pair(PuzzleSolvingTimeFixture::TIME_01, self::OWNER, PlayerFixture::PLAYER_WITH_STRIPE);
        $tookPart = $this->badgeAs(self::OWNER);
        self::assertSame($tookPart, $getNotifications->countUnreadForReader(self::OWNER));

        // The same pair without the owner: it goes
        $this->pair(PuzzleSolvingTimeFixture::TIME_01, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE);
        $notPart = $this->badgeAs(self::OWNER);
        self::assertLessThan($tookPart, $notPart);
        self::assertSame($notPart, $getNotifications->countUnreadForReader(self::OWNER));
    }

    private function pair(string $timeId, string $first, string $second): void
    {
        $puzzlers = array_map(
            static fn (string $playerId): array => ['player_id' => strtolower($playerId), 'player_name' => null, 'player_code' => null, 'player_country' => null, 'is_private' => false],
            [$first, $second],
        );

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET team = :team WHERE id = :id', [
            'team' => json_encode(['team_id' => null, 'puzzlers' => $puzzlers], JSON_THROW_ON_ERROR),
            'id' => $timeId,
        ]);
    }

    public function testARolledBackWritePublishesNothing(): void
    {
        $writeAndFail = $this->writer(fail: true);

        try {
            $this->handleThroughTheBusMiddleware($writeAndFail);
            self::fail('the handler throws');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $this->publishedReaders());
        self::assertSame($this->before, self::getContainer()->get(GetNotifications::class)->countUnreadForReader(self::OWNER), 'rolled back');

        // The same write committed: one update
        $this->handleThroughTheBusMiddleware($this->writer(fail: false));
        self::assertSame([self::OWNER], $this->publishedReaders());
        self::assertSame($this->before + 1, $this->publishedCount(self::OWNER));
    }

    public function testManyReadersAtOnceGoToTheWorker(): void
    {
        $container = self::getContainer();
        $changes = $container->get(NotificationCountChanges::class);
        $followers = [];
        for ($i = 0; $i <= PublishNotificationCountsMiddleware::INLINE_LIMIT; $i++) {
            $followers[] = Uuid::uuid7()->toString();
        }
        $followers[] = self::OWNER;

        $this->handleThroughTheBusMiddleware(new class ($changes, $followers) implements MiddlewareInterface {
            /** @param list<string> $followers */
            public function __construct(private NotificationCountChanges $changes, private array $followers)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                foreach ($this->followers as $follower) {
                    $this->changes->changed($follower);
                }

                return $envelope;
            }
        });

        self::assertSame([], $this->publishedReaders(), 'nothing in the request');

        $queued = $this->queuedCountMessages();
        self::assertCount(1, $queued);
        self::assertSame(array_map('strtolower', $followers), $queued[0]->playerIds);

        $container->get(PublishNotificationCountsHandler::class)($queued[0]);
        self::assertCount(count($followers), self::hub()->getPublishedUpdates());
        self::assertSame($this->before, $this->publishedCount(self::OWNER));
    }

    public function testEvenOneFollowerOfATimeGoesToTheWorker(): void
    {
        $container = self::getContainer();
        $repository = $container->get(NotificationRepository::class);

        // What NotifyWhenPuzzleSolved does in the add-result request
        $this->handleThroughTheBusMiddleware(new class ($repository) implements MiddlewareInterface {
            public function __construct(private NotificationRepository $repository)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->repository->addForSolvingTime(
                    [PlayerFixture::PLAYER_WITH_FAVORITES],
                    NotificationType::SubscribedPlayerAddedTime,
                    Uuid::fromString(PuzzleSolvingTimeFixture::TIME_24),
                    TestClock::now(),
                );

                return $envelope;
            }
        });

        self::assertSame([], $this->publishedReaders(), 'no count and no hub call in the add-result request');
        $queued = $this->queuedCountMessages();
        self::assertCount(1, $queued);
        self::assertSame([self::OWNER], $queued[0]->playerIds);

        $container->get(PublishNotificationCountsHandler::class)($queued[0]);
        self::assertSame($this->before + 1, $this->publishedCount(self::OWNER));
    }

    public function testAHubThatIsDownBreaksNothing(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::hub()->failWith(new \RuntimeException('Hub down'));

        $this->comment('Still saved');
        self::assertResponseIsSuccessful();
        self::assertSame($this->before + 1, $this->badgeAs(self::OWNER), 'the row is written');
    }

    public function testOnlyTheSignedInViewersOwnTopicIsSubscribed(): void
    {
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-controller="mercure-hub"]'), 'a guest subscribes to nothing');
        self::assertCount(0, $crawler->filter('#notifications-unread-count'));
        self::assertStringNotContainsString('/notifications-count/', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $topics = json_decode((string) $crawler->filter('[data-controller="mercure-hub"]')->attr('data-mercure-hub-topics-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($topics);
        self::assertContains(MercureNotifier::notificationsCountTopic(self::OWNER), $topics);
        self::assertCount(1, array_filter($topics, static fn (mixed $topic): bool => is_string($topic) && str_starts_with($topic, '/notifications-count/')), 'nobody else\'s bell');

        $count = $crawler->filter('[data-controller="notifications-dropdown"] data#notifications-unread-count');
        self::assertCount(1, $count);
        self::assertSame((string) $this->before, $count->attr('value'));
        self::assertSame('Notifications (__COUNT__)', $crawler->filter('[data-controller="notifications-dropdown"]')->attr('data-notifications-dropdown-label-value'));
    }

    private function comment(string $text): void
    {
        $this->browser->request('POST', '/en/result/' . self::TIME . '/comments', [
            '_token' => 'csrf-token',
            'text' => $text,
            'parent' => '',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
    }

    /**
     * The players whose bell count was published, by topic
     *
     * @return list<string>
     */
    private function publishedReaders(): array
    {
        $readers = [];

        foreach (self::hub()->getPublishedUpdates() as $update) {
            foreach ($update->getTopics() as $topic) {
                if (is_string($topic) && str_starts_with($topic, '/notifications-count/')) {
                    $readers[] = substr($topic, strlen('/notifications-count/'));
                }
            }
        }

        return $readers;
    }

    private function publishedCount(string $playerId): int
    {
        $updates = array_values(array_filter(
            self::hub()->getPublishedUpdates(),
            static fn (Update $update): bool => $update->getTopics() === [MercureNotifier::notificationsCountTopic($playerId)],
        ));
        self::assertCount(1, $updates);
        self::assertTrue($updates[0]->isPrivate());

        $data = $updates[0]->getData();
        self::assertSame(1, preg_match('/id="notifications-unread-count" value="(\d+)"/', $data, $web));
        self::assertSame(1, preg_match('/id="native-nav-badge-notifications" value="(\d+)"/', $data, $native));
        self::assertSame($web[1], $native[1], 'the apps\' top bar gets the same count');

        return (int) $web[1];
    }

    /**
     * @return list<PublishNotificationCounts>
     */
    private function queuedCountMessages(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);

        $queued = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof PublishNotificationCounts) {
                $queued[] = $message;
            }
        }

        return $queued;
    }

    private function badgeAs(string $playerId): int
    {
        $container = self::getContainer();
        TestingViewer::signIn($container, $playerId);
        $count = $container->get(GetNotifications::class)->countUnreadForPlayer($playerId);
        TestingViewer::signOut($container);

        return $count;
    }

    private function block(string $blocker, string $blocked): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    /**
     * A handler that writes a bell row for the owner - and throws after its flush, before the commit
     */
    private function writer(bool $fail): MiddlewareInterface
    {
        $container = self::getContainer();

        return new class ($container->get(EntityManagerInterface::class), $container->get(PlayerRepository::class), $fail) implements MiddlewareInterface {
            public function __construct(
                private EntityManagerInterface $entityManager,
                private PlayerRepository $playerRepository,
                private bool $fail,
            ) {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->entityManager->persist(new Notification(
                    Uuid::uuid7(),
                    $this->playerRepository->get(PlayerFixture::PLAYER_WITH_FAVORITES),
                    NotificationType::UnlistedPuzzlesFound,
                    TestClock::now(),
                ));
                $this->entityManager->flush();

                if ($this->fail) {
                    throw new \RuntimeException('The handler failed');
                }

                return $envelope;
            }
        };
    }

    /**
     * The bus's own order: the live bell outside the transaction, the handler inside
     */
    private function handleThroughTheBusMiddleware(MiddlewareInterface $handler): void
    {
        $container = self::getContainer();
        self::hub()->reset();
        $container->get(EntityManagerInterface::class)->clear();

        // As MessageBus::dispatch() runs it: the first middleware by hand, the stack positioned on it
        $middleware = new \ArrayIterator([
            $container->get(PublishNotificationCountsMiddleware::class),
            $container->get(TransactionMiddleware::class),
            $handler,
        ]);
        $stack = new StackMiddleware($middleware);

        $middleware->current()->handle(new Envelope(new \stdClass()), $stack);
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
