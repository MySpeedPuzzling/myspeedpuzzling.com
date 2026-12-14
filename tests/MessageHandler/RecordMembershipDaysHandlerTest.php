<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordMembershipDays;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final class RecordMembershipDaysHandlerTest extends KernelTestCase
{
    private Connection $connection;
    private MessageBusInterface $messageBus;
    private DateTimeImmutable $yesterday;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->messageBus = $container->get(MessageBusInterface::class);

        $utc = new DateTimeZone('UTC');
        $now = $container->get(ClockInterface::class)->now()->setTimezone($utc);
        $this->yesterday = new DateTimeImmutable($now->format('Y-m-d'), $utc)->modify('-1 day');
    }

    public function testRecordsWhatMadeEachPlayerAMemberThatDay(): void
    {
        $dayStart = $this->yesterday;

        // A trial that started yesterday afternoon
        $this->insertMembership(PlayerFixture::PLAYER_REGULAR, createdAt: $dayStart->modify('+14 hours'), grantedUntil: $dayStart->modify('+10 days +14 hours'), trialStartedAt: $dayStart->modify('+14 hours'), trialEndsAt: $dayStart->modify('+10 days +14 hours'));
        // A gift voucher that ran out yesterday morning - a member for part of the day
        $this->insertMembership(PlayerFixture::PLAYER_PRIVATE, createdAt: $dayStart->modify('-90 days'), grantedUntil: $dayStart->modify('+9 hours'));
        // A subscription that ended the day before - not a member yesterday
        $this->insertMembership(PlayerFixture::PLAYER_WITH_FAVORITES, createdAt: $dayStart->modify('-90 days'), endsAt: $dayStart->modify('-1 hour'));

        self::assertSame(4, $this->record($this->yesterday));

        $rows = $this->rowsOf($this->yesterday);

        // The fixtures' running Stripe subscriptions
        self::assertSame(['paid' => true, 'trial' => false, 'granted' => false], $rows[PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertSame(['paid' => true, 'trial' => false, 'granted' => false], $rows[PlayerFixture::PLAYER_ADMIN]);
        self::assertSame(['paid' => false, 'trial' => true, 'granted' => false], $rows[PlayerFixture::PLAYER_REGULAR]);
        self::assertSame(['paid' => false, 'trial' => false, 'granted' => true], $rows[PlayerFixture::PLAYER_PRIVATE]);
        self::assertArrayNotHasKey(PlayerFixture::PLAYER_WITH_FAVORITES, $rows);

        // Who billed it: only a paid day has somebody
        self::assertSame('stripe', $this->billedBy(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->billedBy(PlayerFixture::PLAYER_REGULAR));
        self::assertNull($this->billedBy(PlayerFixture::PLAYER_PRIVATE));
    }

    public function testAStorePurchaseIsBilledByTheStoreAndATestPurchaseByNobody(): void
    {
        $this->billThroughStore(PlayerFixture::PLAYER_WITH_STRIPE, 'app_store', 'production');
        $this->billThroughStore(PlayerFixture::PLAYER_ADMIN, 'google_play', 'sandbox');

        self::assertSame(2, $this->record($this->yesterday));

        self::assertSame('app_store', $this->billedBy(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertTrue($this->rowsOf($this->yesterday)[PlayerFixture::PLAYER_ADMIN]['paid']);
        self::assertNull($this->billedBy(PlayerFixture::PLAYER_ADMIN));
    }

    public function testRunningTwiceWritesNothingMore(): void
    {
        self::assertSame(2, $this->record($this->yesterday));
        self::assertSame(0, $this->record($this->yesterday));
        self::assertCount(2, $this->rowsOf($this->yesterday));
    }

    public function testAMembershipCreatedAfterTheDayDoesNotCount(): void
    {
        $twoDaysAgo = $this->yesterday->modify('-1 day');

        // The fixtures' subscriptions were created 60 days ago; this trial only yesterday
        $this->insertMembership(PlayerFixture::PLAYER_REGULAR, createdAt: $this->yesterday->modify('+1 hour'), grantedUntil: $this->yesterday->modify('+10 days'), trialStartedAt: $this->yesterday->modify('+1 hour'), trialEndsAt: $this->yesterday->modify('+10 days'));

        $this->record($twoDaysAgo);

        self::assertArrayNotHasKey(PlayerFixture::PLAYER_REGULAR, $this->rowsOf($twoDaysAgo));
    }

    private function billedBy(string $playerId): mixed
    {
        return $this->connection->fetchOne(
            'SELECT billed_by FROM membership_day WHERE day = :day AND player_id = :player',
            ['day' => $this->yesterday->format('Y-m-d'), 'player' => $playerId],
        );
    }

    private function billThroughStore(string $playerId, string $store, string $environment): void
    {
        $id = Uuid::uuid7()->toString();
        $now = $this->yesterday->format('Y-m-d H:i:s');

        $this->connection->insert('store_subscription', [
            'id' => $id,
            'player_id' => $playerId,
            'store' => $store,
            'store_key' => $id,
            'environment' => $environment,
            'product_id' => 'membership',
            'state' => 'active',
            'auto_renew' => 'true',
            'shared_ownership' => 'false',
            'created_at' => $now,
            'updated_at' => $now,
            'last_synced_at' => $now,
        ]);
        $this->connection->update('membership', ['store_subscription_id' => $id], ['player_id' => $playerId]);
    }

    private function record(DateTimeImmutable $day): int
    {
        $envelope = $this->messageBus->dispatch(new RecordMembershipDays($day));
        $stamp = $envelope->last(HandledStamp::class);
        self::assertNotNull($stamp);
        $written = $stamp->getResult();
        self::assertIsInt($written);

        return $written;
    }

    /**
     * @return array<string, array{paid: bool, trial: bool, granted: bool}>
     */
    private function rowsOf(DateTimeImmutable $day): array
    {
        /** @var list<array{player_id: string, paid: bool, trial: bool, granted: bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT player_id, paid, trial, granted FROM membership_day WHERE day = :day',
            ['day' => $day->format('Y-m-d')],
        );

        $byPlayer = [];

        foreach ($rows as $row) {
            $byPlayer[$row['player_id']] = ['paid' => (bool) $row['paid'], 'trial' => (bool) $row['trial'], 'granted' => (bool) $row['granted']];
        }

        return $byPlayer;
    }

    private function insertMembership(
        string $playerId,
        DateTimeImmutable $createdAt,
        null|DateTimeImmutable $endsAt = null,
        null|DateTimeImmutable $grantedUntil = null,
        null|DateTimeImmutable $trialStartedAt = null,
        null|DateTimeImmutable $trialEndsAt = null,
    ): void {
        $format = static fn (null|DateTimeImmutable $at): null|string => $at?->format('Y-m-d H:i:s');

        $this->connection->insert('membership', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $playerId,
            'created_at' => $format($createdAt),
            'ends_at' => $format($endsAt),
            'granted_until' => $format($grantedUntil),
            'trial_started_at' => $format($trialStartedAt),
            'trial_ends_at' => $format($trialEndsAt),
        ]);
    }
}
