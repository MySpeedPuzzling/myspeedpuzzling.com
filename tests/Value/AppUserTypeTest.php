<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\FreeTrialSource;

final class AppUserTypeTest extends TestCase
{
    private const string NOW = '2027-01-15 12:00:00';

    /**
     * @return iterable<string, array{AppUserType, string, null|array{endsAt?: string, billed?: string, granted?: string}}>
     */
    public static function players(): iterable
    {
        yield 'signed up today' => [AppUserType::NewPlayer, '2027-01-15 11:00:00', null];
        yield 'signed up today, bought at once' => [AppUserType::NewPlayer, '2027-01-15 11:00:00', ['billed' => '2027-02-15']];
        yield 'never a member' => [AppUserType::Free, '2026-01-01', null];
        yield 'subscription runs' => [AppUserType::Paid, '2026-01-01', ['billed' => '2027-02-01']];
        yield 'cancelled, runs out later' => [AppUserType::Paid, '2026-01-01', ['billed' => '2027-02-01', 'endsAt' => '2027-02-01']];
        yield 'subscription ended' => [AppUserType::Free, '2026-01-01', ['billed' => '2026-12-01', 'endsAt' => '2026-12-01']];
        yield 'gift voucher' => [AppUserType::Granted, '2026-01-01', ['granted' => '2027-03-01']];
        yield 'grant ran out' => [AppUserType::Free, '2026-01-01', ['granted' => '2027-01-01']];
    }

    /**
     * @param null|array{endsAt?: string, billed?: string, granted?: string} $dates
     */
    #[DataProvider('players')]
    public function testSaysWhoThePlayerIs(AppUserType $expected, string $registeredAt, null|array $dates): void
    {
        $player = $this->player($registeredAt);
        $at = static fn (null|string $date): null|DateTimeImmutable => $date === null ? null : new DateTimeImmutable($date);
        $membership = $dates === null ? null : new Membership(
            Uuid::uuid7(),
            $player,
            new DateTimeImmutable('2026-06-01'),
            billingPeriodEndsAt: $at($dates['billed'] ?? null),
            endsAt: $at($dates['endsAt'] ?? null),
            grantedUntil: $at($dates['granted'] ?? null),
        );

        self::assertSame($expected, AppUserType::of($player, $membership, new DateTimeImmutable(self::NOW)));
    }

    public function testARunningTrialIsATrial(): void
    {
        $player = $this->player('2026-01-01');
        $membership = Membership::startFreeTrial(Uuid::uuid7(), $player, new DateTimeImmutable('2027-01-14'), FreeTrialSource::MembershipPage);

        self::assertSame(AppUserType::Trial, AppUserType::of($player, $membership, new DateTimeImmutable(self::NOW)));
    }

    private function player(string $registeredAt): Player
    {
        return new Player(Uuid::uuid7(), 'abc123', 'msp|app-user-type', 'Somebody', new DateTimeImmutable($registeredAt));
    }
}
