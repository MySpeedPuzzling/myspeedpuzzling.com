<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RecordReferralClick;
use SpeedPuzzling\Web\Query\GetReferralClicks;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

final class GetReferralClicksTest extends KernelTestCase
{
    public function testBucketsClicksInTheAffiliatesTimeZone(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $clock = new MockClock(new DateTimeImmutable('2026-12-07 22:30', new DateTimeZone('UTC')));
        $container->set(ClockInterface::class, $clock);
        $bus = $container->get(MessageBusInterface::class);

        // 22:30 UTC on Dec 7 = 23:30 in Prague (Dec 7) = 07:30 in Tokyo (Dec 8)
        $bus->dispatch(new RecordReferralClick(PlayerFixture::PLAYER_REGULAR));
        $clock->modify('+1 hour'); // 23:30 UTC = 00:30 in Prague on Dec 8
        $bus->dispatch(new RecordReferralClick(PlayerFixture::PLAYER_REGULAR));
        $bus->dispatch(new RecordReferralClick(PlayerFixture::PLAYER_REGULAR));

        $query = $container->get(GetReferralClicks::class);
        $prague = new DateTimeZone('Europe/Prague');

        self::assertSame(3, $query->totalCount(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $query->totalCount(PlayerFixture::PLAYER_ADMIN));

        $perDay = $query->perDay(
            PlayerFixture::PLAYER_REGULAR,
            $prague,
            new DateTimeImmutable('2026-12-06', $prague),
            new DateTimeImmutable('2026-12-08', $prague),
        );
        self::assertSame(['2026-12-06' => 0, '2026-12-07' => 1, '2026-12-08' => 2], $perDay);

        $perHour = $query->perHour(PlayerFixture::PLAYER_REGULAR, $prague, new DateTimeImmutable('2026-12-08', $prague));
        self::assertCount(24, $perHour);
        self::assertSame(2, $perHour[0]);
        self::assertSame(2, array_sum($perHour));

        $tokyo = new DateTimeZone('Asia/Tokyo');
        $perHourTokyo = $query->perHour(PlayerFixture::PLAYER_REGULAR, $tokyo, new DateTimeImmutable('2026-12-08', $tokyo));
        self::assertSame(1, $perHourTokyo[7]);
        self::assertSame(2, $perHourTokyo[8]);
    }
}
