<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineRounds\CompetitorsOpenRound;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\ChecksInAtTheVenue;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * When a competitor's round is open - check-in, countdown, running, extra time, the lounge after it. The round takes 60
 * minutes, now is 2026-10-14 12:00 (TestClock). What the event page does with it: OpenMyCompetitionPageTest.
 */
final class CompetitorsOpenRoundTest extends KernelTestCase
{
    use ChecksInAtTheVenue;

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
        $this->database->executeStatement(
            "INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at, kept_open) VALUES (:id, :competition, :scope, 'open', false, '2026-10-14 10:00:00', false)",
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope],
        );

        self::assertTrue($this->isOpen('11:10', 'running', planned: '11:10'), 'running');
        self::assertFalse($this->isOpen('10:50', 'running', planned: '10:50'), 'over');

        $this->database->executeStatement('UPDATE online_round SET extra_minutes = 15 WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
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
     * Checked in with a partner's name, no host has confirmed it: entered in no round, their page says "a host confirms"
     */
    public function testWhoWaitsForAHostToConfirmThePartnerHasAnOpenRoundToo(): void
    {
        $pairs = $this->pairRound();
        // The solo round is not theirs
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        self::assertFalse($this->arthurHasAnOpenRound(), 'not checked in');

        self::assertTrue($this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online']])->isIn());
        self::assertTrue($this->arthurHasAnOpenRound(), 'check-in');

        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 15:01:00' WHERE competition_id = :id", ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        self::assertFalse($this->arthurHasAnOpenRound(), 'before check-in opens');

        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id", ['id' => $pairs]);
        self::assertTrue($this->arthurHasAnOpenRound(), 'running, a host can still confirm');
    }

    private function arthurHasAnOpenRound(): bool
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        self::getContainer()->get(PartnersOfEvent::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);

        return self::getContainer()->get(CompetitorsOpenRound::class)->has(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
        );
    }

    /**
     * @param string $planned today's planned start
     */
    private function isOpen(null|string $stopwatchStart = null, null|string $status = null, string $planned = '18:00'): bool
    {
        $this->database->executeStatement(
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
}
