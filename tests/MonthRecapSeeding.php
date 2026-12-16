<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;

/**
 * A finished December for PLAYER_REGULAR, and the day somebody looks at it (docs/features/month-recap.md)
 */
trait MonthRecapSeeding
{
    use ClonesSolvingTimes;

    private null|MockClock $recapClock = null;

    private function browserOn(string $now, string $viewer = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        // One kernel for all the requests, so the clock set here stays
        $browser->disableReboot();
        $this->itIs($now);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE player SET timezone = 'Europe/Prague'");
        TestingLogin::asPlayer($browser, $viewer);

        return $browser;
    }

    private function itIs(string $now): void
    {
        if ($this->recapClock !== null) {
            $this->recapClock->modify($now);

            return;
        }

        $this->recapClock = new MockClock(new DateTimeImmutable($now, new DateTimeZone('UTC')));
        self::getContainer()->set(ClockInterface::class, $this->recapClock);
    }

    private function solvedOn(string $finishedAt, int $seconds = 3000, string $puzzleId = PuzzleFixture::PUZZLE_500_01): string
    {
        return $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_01, [
            'finished_at' => $finishedAt, 'tracked_at' => $finishedAt, 'suspicious' => false, 'seconds_to_solve' => $seconds, 'puzzle_id' => $puzzleId, 'first_attempt' => false,
        ]);
    }
}
