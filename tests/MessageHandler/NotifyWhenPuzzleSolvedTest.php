<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Utils\Json;
use Ramsey\Uuid\Rfc4122\FieldsInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Message\PushTimeAddedWithYou;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class NotifyWhenPuzzleSolvedTest extends KernelTestCase
{
    private const string PLAYER_ADMIN_USER_ID = 'auth0|admin003';
    private const string PLAYER_PRIVATE_USER_ID = 'auth0|private002';

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var MessageBusInterface $messageBus */
        $messageBus = $container->get(MessageBusInterface::class);
        $this->messageBus = $messageBus;

        /** @var Connection $database */
        $database = $container->get(Connection::class);
        $this->database = $database;

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;
    }

    public function testEveryFollowerGetsExactlyOneNotificationWithTheSameFieldsAsBefore(): void
    {
        $followers = $this->createFollowersOf([PlayerFixture::PLAYER_REGULAR], 12);
        // The fixture player already follows the regular player (and admin)
        $followers[] = PlayerFixture::PLAYER_WITH_FAVORITES;

        $before = TestClock::now()->modify('-1 second');
        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01);
        $after = TestClock::now()->modify('+1 second');

        $notifications = $this->notificationsOf($timeId);

        self::assertEqualsCanonicalizing($followers, array_column($notifications, 'player_id'));

        foreach ($notifications as $notification) {
            $id = Uuid::fromString($notification['id']);
            $fields = $id->getFields();
            self::assertInstanceOf(FieldsInterface::class, $fields);
            self::assertSame(7, $fields->getVersion(), 'Notification ids stay uuid7');

            self::assertSame(NotificationType::SubscribedPlayerAddedTime->value, $notification['type']);
            self::assertNull($notification['read_at']);
            self::assertNull($notification['target_transfer_id']);
            self::assertNull($notification['target_change_request_id']);
            self::assertNull($notification['target_merge_request_id']);
            self::assertNull($notification['target_sold_swapped_item_id']);
            self::assertNull($notification['target_conversation_id']);

            $notifiedAt = new DateTimeImmutable($notification['notified_at']);
            self::assertGreaterThanOrEqual($before->getTimestamp(), $notifiedAt->getTimestamp());
            self::assertLessThanOrEqual($after->getTimestamp(), $notifiedAt->getTimestamp());
        }

        // Nobody else is notified - the solver does not follow themselves
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, array_column($notifications, 'player_id'));
    }

    public function testFanOutIsOneInsertWhateverTheNumberOfFollowers(): void
    {
        $this->createFollowersOf([PlayerFixture::PLAYER_REGULAR], 25);

        /** @var DebugDataHolder $debugDataHolder */
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        $debugDataHolder->reset();

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01);

        /** @var list<array{sql: string}> $executed */
        $executed = $debugDataHolder->getData()['default'] ?? [];
        $queries = array_column($executed, 'sql');
        $notificationInserts = array_filter(
            $queries,
            static fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO notification'),
        );

        self::assertCount(26, $this->notificationsOf($timeId));
        self::assertCount(1, $notificationInserts, 'All followers are notified by a single INSERT');
        // 53 queries before the fan-out became one INSERT (one per follower + loading the follower entities);
        // one of them asks who blocks the solver, 6 record the solve's prediction (a savepoint pair + the 4 reads
        // of a personal prediction - prediction history, SolvingTimePredictor), 3 guard against saving it twice (the
        // lock on the id, the id lookup + GetRecentIdenticalSolvingTime, docs/features/duplicate-results.md), 3 look
        // for a twin right after the save (a savepoint pair + the scoped candidate query, DetectDuplicateResultsOnSave),
        // 4 dispatch RecalculateBadgesForPlayer + AwardXpForSolvingTime (async - a savepoint pair each, the
        // doctrine_transaction middleware wraps every dispatch inside the open transaction), 1 inserts the live
        // side-by-side prediction row in the same flush (solving_time_prediction, prediction model v3 - the fit's
        // parameters ride on the ratio read, no statement of their own), 2 dispatch PushFollowedPlayerTime (async - its
        // savepoint pair; the push handler asks who of the followers has a phone, never here), 2 queue Home's feed row
        // (RecordResultInFeed, async - its savepoint pair; docs/features/home-feed/phase-2-feed.md), 2 queue the look at the To do
        // lists (SettleToDoItems, async - its savepoint pair; docs/features/collections/types-and-look.md), 1 asks which of the
        // followers switched followed puzzlers' times off (docs/features/notifications.md "Settings")
        self::assertLessThanOrEqual(52, count($queries), implode("\n", $queries));
    }

    public function testTeamMemberFollowedTwiceIsNotifiedOnceAndPrivateMembersNotifyNobody(): void
    {
        // PLAYER_WITH_FAVORITES follows both the regular player and the admin
        $adminOnlyFollowers = $this->createFollowersOf([PlayerFixture::PLAYER_ADMIN], 2);
        $privateOnlyFollowers = $this->createFollowersOf([PlayerFixture::PLAYER_PRIVATE], 2);

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#admin', '#player2', 'Guest Puzzler']);

        $notifiedPlayers = array_column($this->notificationsOf($timeId), 'player_id');

        // And the two in the team, the private one too; a guest has no account
        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_WITH_FAVORITES, ...$adminOnlyFollowers, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE],
            $notifiedPlayers,
        );
        self::assertEmpty(array_intersect($privateOnlyFollowers, $notifiedPlayers));
    }

    /**
     * Reported by a player 2026-12-16: they follow their pair partner, saved the pair's result and were told about it.
     */
    public function testWhoSavedTheResultIsNotNotifiedAboutItButTheirPartnerWhoFollowsThemIs(): void
    {
        $this->follow(PlayerFixture::PLAYER_REGULAR, [PlayerFixture::PLAYER_ADMIN]);
        $this->follow(PlayerFixture::PLAYER_ADMIN, [PlayerFixture::PLAYER_REGULAR]);

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#admin']);

        // The partner's is news about them, the follower's one of the followed puzzlers' times
        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_ADMIN => 'TimeAddedWithYou', PlayerFixture::PLAYER_WITH_FAVORITES => 'SubscribedPlayerAddedTime'],
            array_column($this->notificationsOf($timeId), 'type', 'player_id'),
        );
    }

    public function testWhoSavedTheResultIsNotNotifiedThroughAPrivatePartnerWhoAllowsThem(): void
    {
        $this->follow(PlayerFixture::PLAYER_ADMIN, [PlayerFixture::PLAYER_PRIVATE]);
        $this->allow(PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN);

        $timeId = $this->addTime(self::PLAYER_ADMIN_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#player2']);

        self::assertNotContains(PlayerFixture::PLAYER_ADMIN, array_column($this->notificationsOf($timeId), 'player_id'));
    }

    public function testFollowerWhoBlocksTheSolverIsNotNotified(): void
    {
        $followers = $this->createFollowersOf([PlayerFixture::PLAYER_REGULAR], 3);
        $this->block($followers[0], PlayerFixture::PLAYER_REGULAR);
        // A block in the other direction changes nothing
        $this->block(PlayerFixture::PLAYER_REGULAR, $followers[1]);

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01);

        self::assertEqualsCanonicalizing(
            [$followers[1], $followers[2], PlayerFixture::PLAYER_WITH_FAVORITES],
            array_column($this->notificationsOf($timeId), 'player_id'),
        );
    }

    public function testFollowerWhoBlocksAnyGroupMemberIsNotNotified(): void
    {
        $followers = $this->createFollowersOf([PlayerFixture::PLAYER_REGULAR], 2);
        // The private partner notifies nobody, but would be shown in the notification
        $this->block($followers[0], PlayerFixture::PLAYER_PRIVATE);

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#player2']);

        self::assertEqualsCanonicalizing(
            [$followers[1], PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_PRIVATE],
            array_column($this->notificationsOf($timeId), 'player_id'),
        );
    }

    /**
     * Who is in the result hears of it without following anybody, whoever saved it - also somebody private to them. Their phones are
     * asked as what they are, never as followers too
     */
    public function testEverybodyInTheGroupIsToldAlsoWithoutFollowingAnybody(): void
    {
        $this->database->executeStatement("UPDATE player SET favorite_players = '[]'");
        // UserBlockFixture: the regular player blocks the private one
        $this->database->executeStatement('DELETE FROM user_block');

        $timeId = $this->addTime(self::PLAYER_PRIVATE_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#admin', '#player1', 'Guest Puzzler']);

        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_ADMIN => 'TimeAddedWithYou', PlayerFixture::PLAYER_REGULAR => 'TimeAddedWithYou'],
            array_column($this->notificationsOf($timeId), 'type', 'player_id'),
        );
        self::assertCount(2, $this->notificationsOf($timeId));
        self::assertSame([], $this->playersAskedForAPushAbout($timeId));
        self::assertEquals(array_column($this->notificationsOf($timeId), 'id', 'player_id'), $this->membersAskedForAPushAbout($timeId));

        $this->follow(PlayerFixture::PLAYER_ADMIN, [PlayerFixture::PLAYER_REGULAR]);
        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_02, ['#admin', '#player2']);

        self::assertCount(2, $this->notificationsOf($timeId));
        self::assertSame([], $this->playersAskedForAPushAbout($timeId));
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE], array_keys($this->membersAskedForAPushAbout($timeId)));
    }

    /**
     * An online round's result goes to the profiles by itself, official times are saved together: no phone is asked
     */
    public function testAResultNobodyTypedJustNowAsksNoPhoneOfTheGroup(): void
    {
        $this->database->executeStatement("UPDATE player SET favorite_players = '[]'");

        $online = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#admin'], SolvingTimeSource::OnlineRound);
        self::assertSame([PlayerFixture::PLAYER_ADMIN], array_column($this->notificationsOf($online), 'player_id'), 'The bell has it.');
        self::assertSame([], $this->membersAskedForAPushAbout($online));

        foreach ([SolvingTimeSource::OfficialEntry, SolvingTimeSource::Bulk] as $source) {
            $several = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_02, ['#admin'], $source);
            self::assertSame([], $this->notificationsOf($several), $source->value);
            self::assertSame([], $this->membersAskedForAPushAbout($several), $source->value);
            $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => $several->toString()]);
        }

        self::assertCount(1, $this->membersAskedForAPushAbout($this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_02, ['#admin'], SolvingTimeSource::Api)));
    }

    public function testAMemberWhoBlocksSomebodyInTheGroupIsNotTold(): void
    {
        $this->database->executeStatement("UPDATE player SET favorite_players = '[]'");
        $this->block(PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE);

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#admin', '#player2']);

        self::assertSame([PlayerFixture::PLAYER_PRIVATE], array_column($this->notificationsOf($timeId), 'player_id'));
    }

    public function testWithGuestsOnlyThereIsNobodyToTell(): void
    {
        $this->database->executeStatement("UPDATE player SET favorite_players = '[]'");

        self::assertSame([], $this->notificationsOf($this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['Guest Puzzler', 'Another Guest'])));
    }

    /**
     * "New times from puzzlers I follow" off (docs/features/notifications.md "Settings"): no bell row and no push, also
     * through a private player's allow list; switched on again they come back. No settings row = on.
     */
    public function testFollowerWhoSwitchedFollowedTimesOffGetsNeitherBellRowNorPush(): void
    {
        $followers = $this->createFollowersOf([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE], 3);
        $this->allow(PlayerFixture::PLAYER_PRIVATE, $followers[0]);
        $this->allow(PlayerFixture::PLAYER_PRIVATE, $followers[1]);
        $this->switchFollowedTimes($followers[0], false);

        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01);
        $expected = [$followers[1], $followers[2], PlayerFixture::PLAYER_WITH_FAVORITES];

        self::assertEqualsCanonicalizing($expected, array_column($this->notificationsOf($timeId), 'player_id'));
        self::assertEqualsCanonicalizing($expected, $this->playersAskedForAPushAbout($timeId));

        $privateTimeId = $this->addTime(self::PLAYER_PRIVATE_USER_ID, PuzzleFixture::PUZZLE_1500_01);
        self::assertSame([$followers[1]], array_column($this->notificationsOf($privateTimeId), 'player_id'));

        $this->switchFollowedTimes($followers[0], true);
        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_02);
        self::assertContains($followers[0], array_column($this->notificationsOf($timeId), 'player_id'));
    }

    public function testAResultOfTheirOwnGroupStillReachesWhoSwitchedFollowedTimesOff(): void
    {
        $this->follow(PlayerFixture::PLAYER_ADMIN, [PlayerFixture::PLAYER_REGULAR]);
        $this->switchFollowedTimes(PlayerFixture::PLAYER_ADMIN, false);

        $together = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_01, ['#admin']);
        $alone = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1500_02);

        self::assertContains(PlayerFixture::PLAYER_ADMIN, array_column($this->notificationsOf($together), 'player_id'));
        self::assertNotContains(PlayerFixture::PLAYER_ADMIN, array_column($this->notificationsOf($alone), 'player_id'));
    }

    public function testPrivateSoloPlayerNotifiesNobody(): void
    {
        $this->createFollowersOf([PlayerFixture::PLAYER_PRIVATE], 3);

        $timeId = $this->addTime(self::PLAYER_PRIVATE_USER_ID, PuzzleFixture::PUZZLE_1500_01);

        self::assertSame([], $this->notificationsOf($timeId));
    }

    /**
     * docs/features/private-profile-allow-list.md: following a private player is anybody's choice,
     * hearing about them is the private player's - only followers on their allow list are told.
     */
    public function testPrivateSoloPlayerNotifiesOnlyFollowersOnTheirAllowList(): void
    {
        [$allowedFollower, $follower] = $this->createFollowersOf([PlayerFixture::PLAYER_PRIVATE], 2);
        [$allowedButNotFollowing] = $this->createFollowersOf([PlayerFixture::PLAYER_ADMIN], 1);
        $this->allow(PlayerFixture::PLAYER_PRIVATE, $allowedFollower);
        $this->allow(PlayerFixture::PLAYER_PRIVATE, $allowedButNotFollowing);

        $timeId = $this->addTime(self::PLAYER_PRIVATE_USER_ID, PuzzleFixture::PUZZLE_1500_01);

        self::assertSame([$allowedFollower], array_column($this->notificationsOf($timeId), 'player_id'));
        self::assertNotContains($follower, array_column($this->notificationsOf($timeId), 'player_id'));
    }

    public function testAllowedFollowerThePrivatePlayerBlockedIsNotNotified(): void
    {
        [$allowedFollower] = $this->createFollowersOf([PlayerFixture::PLAYER_PRIVATE], 1);
        $this->allow(PlayerFixture::PLAYER_PRIVATE, $allowedFollower);
        $this->block(PlayerFixture::PLAYER_PRIVATE, $allowedFollower);

        $timeId = $this->addTime(self::PLAYER_PRIVATE_USER_ID, PuzzleFixture::PUZZLE_1500_01);

        self::assertSame([], $this->notificationsOf($timeId));
    }

    public function testPlayerWithoutFollowersNotifiesNobody(): void
    {
        $this->database->executeStatement("UPDATE player SET favorite_players = '[]'");

        $timeId = $this->addTime(self::PLAYER_ADMIN_USER_ID, PuzzleFixture::PUZZLE_1500_01);

        self::assertSame([], $this->notificationsOf($timeId));
    }

    /**
     * @param list<string> $followedPlayerIds
     */
    private function follow(string $followerId, array $followedPlayerIds): void
    {
        $this->database->executeStatement(
            'UPDATE player SET favorite_players = CAST(:favorites AS json) WHERE id = :id',
            ['favorites' => Json::encode($followedPlayerIds), 'id' => $followerId],
        );
    }

    private function switchFollowedTimes(string $playerId, bool $on): void
    {
        $this->messageBus->dispatch(new EditMessagingSettings($playerId, null, null, null, null, null, notifyFollowedTimes: $on));
    }

    /**
     * @return list<string>
     */
    private function playersAskedForAPushAbout(UuidInterface $timeId): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof PushFollowedPlayerTime && $message->solvingTimeId->equals($timeId)) {
                return $message->playerIds;
            }
        }

        return [];
    }

    /**
     * @return array<string, string> player => their bell row
     */
    private function membersAskedForAPushAbout(UuidInterface $timeId): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof PushTimeAddedWithYou && $message->solvingTimeId->equals($timeId)) {
                self::assertFalse($message->wasHidden);

                return $message->notificationIds;
            }
        }

        return [];
    }

    private function allow(string $ownerId, string $viewerId): void
    {
        $this->database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => $ownerId, 'viewer' => $viewerId],
        );
    }

    private function block(string $blockerId, string $blockedId): void
    {
        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blockerId, 'blocked' => $blockedId],
        );
    }

    /**
     * @param list<string> $followedPlayerIds
     * @return list<string>
     */
    private function createFollowersOf(array $followedPlayerIds, int $count): array
    {
        $followerIds = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7();
            $this->entityManager->persist(new Player(
                id: $id,
                code: 'follower' . substr(str_replace('-', '', $id->toString()), -12),
                userId: null,
                name: 'Follower ' . $i,
                registeredAt: TestClock::now(),
            ));
            $followerIds[] = $id->toString();
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        foreach ($followerIds as $followerId) {
            $this->follow($followerId, $followedPlayerIds);
        }

        return $followerIds;
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function addTime(string $userId, string $puzzleId, array $groupPlayers = [], null|SolvingTimeSource $createdVia = null): UuidInterface
    {
        $timeId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: '01:30:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
            createdVia: $createdVia,
        ));

        return $timeId;
    }

    /**
     * @return list<array{id: string, player_id: string, type: string, notified_at: string, read_at: null|string, target_transfer_id: null|string, target_change_request_id: null|string, target_merge_request_id: null|string, target_sold_swapped_item_id: null|string, target_conversation_id: null|string}>
     */
    private function notificationsOf(UuidInterface $timeId): array
    {
        /** @var list<array{id: string, player_id: string, type: string, notified_at: string, read_at: null|string, target_transfer_id: null|string, target_change_request_id: null|string, target_merge_request_id: null|string, target_sold_swapped_item_id: null|string, target_conversation_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT id, player_id, type, notified_at, read_at, target_transfer_id, target_change_request_id,
                    target_merge_request_id, target_sold_swapped_item_id, target_conversation_id
             FROM notification
             WHERE target_solving_time_id = :timeId',
            ['timeId' => $timeId->toString()],
        );

        return $rows;
    }
}
