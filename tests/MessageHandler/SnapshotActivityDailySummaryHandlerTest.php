<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\SnapshotActivityDailySummary;
use SpeedPuzzling\Web\MessageHandler\SnapshotActivityDailySummaryHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The target day is fixed far in the past so fixture players (registered at
 * fixture-load time = today) cannot pollute the new_registrations counts.
 */
final class SnapshotActivityDailySummaryHandlerTest extends KernelTestCase
{
    private const string DAY = '2020-06-15';

    private SnapshotActivityDailySummaryHandler $handler;
    private Connection $connection;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->handler = $container->get(SnapshotActivityDailySummaryHandler::class);
        $this->connection = $container->get(Connection::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testAggregatesByLocaleWithMembershipsAndRegistrations(): void
    {
        $registeredOnDay = new DateTimeImmutable(self::DAY . ' 10:00:00', new DateTimeZone('UTC'));
        $registeredEarlier = new DateTimeImmutable('2020-01-01 10:00:00', new DateTimeZone('UTC'));

        // cs: two active players, one with a live membership, one registered on the day
        $csActiveMember = $this->createPlayer('cs', $registeredOnDay);
        $csActiveExpired = $this->createPlayer('cs', $registeredEarlier);
        // en: one active player, no membership
        $enActive = $this->createPlayer('en', $registeredEarlier);
        // no locale: registered on the day but NOT active - registrations only
        $this->createPlayer(null, $registeredOnDay);

        $now = TestClock::now();
        $this->entityManager->persist(new Membership(
            id: Uuid::uuid7(),
            player: $csActiveMember,
            createdAt: $now,
            grantedUntil: $now->modify('+1 month'),
        ));
        $this->entityManager->persist(new Membership(
            id: Uuid::uuid7(),
            player: $csActiveExpired,
            createdAt: $now,
            grantedUntil: $now->modify('-1 month'),
        ));
        $this->entityManager->flush();

        $this->insertActivity($csActiveMember, self::DAY);
        $this->insertActivity($csActiveExpired, self::DAY);
        $this->insertActivity($enActive, self::DAY);

        $rows = ($this->handler)(new SnapshotActivityDailySummary(self::DAY));

        self::assertSame(3, $rows);
        self::assertSame(['active_players' => 2, 'active_members' => 1, 'new_registrations' => 1], $this->fetchSummary('cs'));
        self::assertSame(['active_players' => 1, 'active_members' => 0, 'new_registrations' => 0], $this->fetchSummary('en'));
        self::assertSame(['active_players' => 0, 'active_members' => 0, 'new_registrations' => 1], $this->fetchSummary('unknown'));
    }

    public function testRerunReplacesTheDayIdempotently(): void
    {
        $player = $this->createPlayer('fr', new DateTimeImmutable('2020-01-01', new DateTimeZone('UTC')));
        $this->insertActivity($player, self::DAY);

        ($this->handler)(new SnapshotActivityDailySummary(self::DAY));
        ($this->handler)(new SnapshotActivityDailySummary(self::DAY));

        /** @var int|string $count */
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM activity_daily_summary WHERE day = :day',
            ['day' => self::DAY],
        );

        self::assertSame(1, (int) $count);
        self::assertSame(['active_players' => 1, 'active_members' => 0, 'new_registrations' => 0], $this->fetchSummary('fr'));
    }

    public function testCountsActivePlayersPerPlatform(): void
    {
        $registeredEarlier = new DateTimeImmutable('2020-01-01 10:00:00', new DateTimeZone('UTC'));

        $webOnly = $this->createPlayer('de', $registeredEarlier);
        $iosOnly = $this->createPlayer('de', $registeredEarlier);
        $webAndAndroid = $this->createPlayer('de', $registeredEarlier);
        // A row from before the split names no flags - the column defaults read it as web
        $legacy = $this->createPlayer('de', $registeredEarlier);

        $this->insertActivity($webOnly, self::DAY, ['seen_web' => true, 'seen_ios' => false, 'seen_android' => false, 'seen_web_ios' => true, 'seen_web_computer' => true]);
        $this->insertActivity($iosOnly, self::DAY, ['seen_web' => false, 'seen_ios' => true, 'seen_android' => false]);
        $this->insertActivity($webAndAndroid, self::DAY, ['seen_web' => true, 'seen_ios' => false, 'seen_android' => true, 'seen_web_android' => true, 'seen_web_computer' => true]);
        $this->insertActivity($legacy, self::DAY);

        ($this->handler)(new SnapshotActivityDailySummary(self::DAY));

        /** @var false|array{active_players: int|string, active_web: int|string, active_ios: int|string, active_android: int|string, active_web_ios: int|string, active_web_android: int|string, active_web_computer: int|string} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT active_players, active_web, active_ios, active_android, active_web_ios, active_web_android, active_web_computer
             FROM activity_daily_summary WHERE day = :day AND locale = :locale',
            ['day' => self::DAY, 'locale' => 'de'],
        );

        self::assertNotFalse($row);
        // Distinct total stays 4; the platforms overlap (one player on web and Android)
        self::assertSame(
            ['active_players' => 4, 'active_web' => 3, 'active_ios' => 1, 'active_android' => 1, 'active_web_ios' => 1, 'active_web_android' => 1, 'active_web_computer' => 2],
            array_map(intval(...), $row),
        );
    }

    private function createPlayer(null|string $locale, DateTimeImmutable $registeredAt): Player
    {
        $player = new Player(
            Uuid::uuid7(),
            // 16 random hex digits: 4 (65,536 codes) collided with another player on CI (2026-11-11)
            'ADSN' . bin2hex(random_bytes(8)),
            'msp|' . bin2hex(random_bytes(8)),
            null,
            $registeredAt,
        );

        if ($locale !== null) {
            $player->changeLocale($locale);
        }

        $this->entityManager->persist($player);
        $this->entityManager->flush();

        return $player;
    }

    /**
     * @param array<string, bool> $platformFlags seen_* columns; none = the column defaults
     */
    private function insertActivity(Player $player, string $day, array $platformFlags = []): void
    {
        $this->connection->insert('player_activity_day', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $player->id->toString(),
            'day' => $day,
            'first_seen_at' => $day . ' 08:00:00+00:00',
            ...$platformFlags,
        ], array_map(static fn (): ParameterType => ParameterType::BOOLEAN, $platformFlags));
    }

    /**
     * @return array{active_players: int, active_members: int, new_registrations: int}
     */
    private function fetchSummary(string $locale): array
    {
        /** @var false|array{active_players: int|string, active_members: int|string, new_registrations: int|string} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT active_players, active_members, new_registrations
             FROM activity_daily_summary WHERE day = :day AND locale = :locale',
            ['day' => self::DAY, 'locale' => $locale],
        );

        self::assertNotFalse($row, sprintf('Expected a summary row for locale %s', $locale));

        return [
            'active_players' => (int) $row['active_players'],
            'active_members' => (int) $row['active_members'],
            'new_registrations' => (int) $row['new_registrations'],
        ];
    }
}
