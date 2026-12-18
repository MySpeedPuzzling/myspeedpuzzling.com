<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ActiveMembership;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The SQL says the same as PlayerProfile::$activeMembership, which every page asks.
 */
final class ActiveMembershipTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{null|DateTimeImmutable, null|DateTimeImmutable, null|DateTimeImmutable, bool}> ends at, billing period ends at, granted until
     */
    public static function memberships(): iterable
    {
        yield 'running' => [null, TestClock::now()->modify('+10 days'), null, true];
        yield 'running, the payment is a moment late' => [null, TestClock::now()->modify('-1 hour'), null, true];
        yield 'cancelled, paid for a while' => [TestClock::now()->modify('+3 days'), TestClock::now()->modify('+3 days'), null, true];
        yield 'ended' => [TestClock::now()->modify('-1 day'), TestClock::now()->modify('-1 day'), null, false];
        yield 'ended this very moment' => [TestClock::now(), null, null, false];
        yield 'a gift runs' => [null, null, TestClock::now()->modify('+5 days'), true];
        yield 'a gift is over' => [null, null, TestClock::now()->modify('-5 days'), false];
        yield 'ended, a gift runs' => [TestClock::now()->modify('-1 day'), null, TestClock::now()->modify('+5 days'), true];
        yield 'nothing' => [null, null, null, false];
    }

    #[DataProvider('memberships')]
    public function testBothSayTheSame(null|DateTimeImmutable $endsAt, null|DateTimeImmutable $billingPeriodEndsAt, null|DateTimeImmutable $grantedUntil, bool $active): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $database->update('membership', [
            'ends_at' => $endsAt?->format('Y-m-d H:i:s'),
            'billing_period_ends_at' => $billingPeriodEndsAt?->format('Y-m-d H:i:s'),
            'granted_until' => $grantedUntil?->format('Y-m-d H:i:s'),
        ], ['player_id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        self::assertSame($active, $database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM membership m WHERE m.player_id = :player AND ' . ActiveMembership::SQL . ')',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'now' => TestClock::sqlParameter()],
        ));
        self::assertSame($active, self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_WITH_STRIPE)->activeMembership);
    }
}
