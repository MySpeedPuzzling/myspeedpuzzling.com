<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineRounds\CompetitorsOpenRound;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * When a competitor's round is open - check-in, countdown, running, extra time, the lounge after it. The round takes 60
 * minutes, now is 2026-10-14 12:00 (TestClock). What the event page does with it: OpenMyCompetitionPageTest.
 */
final class CompetitorsOpenRoundTest extends KernelTestCase
{
    public function testTheRoundIsOpenFromCheckInUntilTheLoungeCloses(): void
    {
        self::assertFalse($this->isOpen(planned: '15:01'), 'before check-in');
        self::assertTrue($this->isOpen(planned: '15:00'), 'check-in, 3 hours before');
        self::assertTrue($this->isOpen(planned: '11:50'), 'late, not started yet');
        self::assertFalse($this->isOpen(planned: '09:00'), 'never started, the day is over');

        self::assertTrue($this->isOpen('12:05', 'running', planned: '15:30'), 'countdown');
        self::assertTrue($this->isOpen('11:50', 'running', planned: '11:50'), 'running');
        self::assertTrue($this->isOpen('09:01', 'running', planned: '09:00'), 'over, the lounge is open for 2 hours');
        self::assertFalse($this->isOpen('09:00', 'running', planned: '09:00'), 'over, the lounge is closed too');
    }

    public function testAClosedLoungeEndsItButNeverWhileSomebodyIsStillPuzzling(): void
    {
        $scope = array_key_first(self::getContainer()->get(LoungeDays::class)->allOf(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP));
        self::assertIsString($scope);
        // The day of the test's rounds
        $scope = str_replace('2026-11-04', '2026-10-14', $scope);
        $this->connection()->executeStatement(
            "INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at, kept_open) VALUES (:id, :competition, :scope, 'open', false, '2026-10-14 10:00:00', false)",
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope],
        );

        self::assertTrue($this->isOpen('11:10', 'running', planned: '11:10'), 'running');
        self::assertFalse($this->isOpen('10:50', 'running', planned: '10:50'), 'over');

        $this->connection()->executeStatement('UPDATE online_round SET extra_minutes = 15 WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        self::assertTrue($this->isOpen('10:50', 'running', planned: '10:50'), 'extra time');
        self::assertFalse($this->isOpen('10:40', 'running', planned: '10:40'), 'after the extra time');
    }

    public function testARoundOfOthersIsNotTheirs(): void
    {
        self::assertTrue($this->isOpen('11:50', 'running', planned: '11:50'));
        self::assertFalse(self::getContainer()->get(CompetitorsOpenRound::class)->has(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN,
        ));
    }

    /**
     * @param string $planned today's planned start
     */
    private function isOpen(null|string $stopwatchStart = null, null|string $status = null, string $planned = '18:00'): bool
    {
        $this->connection()->executeStatement(
            'UPDATE competition_round SET starts_at = :planned, stopwatch_status = :status, stopwatch_started_at = :start WHERE id = :id',
            [
                'planned' => "2026-10-14 {$planned}:00",
                'status' => $status,
                'start' => $status === null ? null : "2026-10-14 {$stopwatchStart}:00",
                'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            ],
        );
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        return self::getContainer()->get(CompetitorsOpenRound::class)->has(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            OnlineRoundsFixture::PARTICIPANT_CONNECTED,
        );
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
