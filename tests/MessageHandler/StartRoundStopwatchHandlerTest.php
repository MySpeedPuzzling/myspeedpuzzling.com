<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\MessageHandler\StartRoundStopwatchHandler;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Value\RoundStopwatchRefusal;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use SpeedPuzzling\Web\Services\RoundStopwatchReveal;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

final class StartRoundStopwatchHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private CompetitionRoundRepository $competitionRoundRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->competitionRoundRepository = self::getContainer()->get(CompetitionRoundRepository::class);
    }

    public function testStartSetsTimestampAndStatus(): void
    {
        $this->messageBus->dispatch(new StartRoundStopwatch(
            roundId: CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
        ));

        $round = $this->competitionRoundRepository->get(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        self::assertNotNull($round->stopwatchStartedAt);
        self::assertSame('running', $round->stopwatchStatus);
    }

    /**
     * An online round that ended ("End now") is never resumed (docs/features/online-competitions/README.md §5.1): the
     * Start is refused, the start and the end stay where they were - a Reset runs it again
     */
    public function testAnEndedOnlineRoundIsNotStartedAgain(): void
    {
        $startedAt = new DateTimeImmutable('2026-11-10 18:00:00', new DateTimeZone('UTC'));
        $round = $this->competitionRoundRepository->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $round->startStopwatch($startedAt, onlineTiming: true);
        $round->endStopwatch($startedAt->modify('+20 minutes'));

        try {
            $this->handlerAt($startedAt->modify('+25 minutes'))(new StartRoundStopwatch(roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO));
            self::fail('An ended online round must not start again');
        } catch (RoundStopwatchRefused $refused) {
            self::assertSame(RoundStopwatchRefusal::EndedUseReset, $refused->reason);
        }

        self::assertSame('stopped', $round->stopwatchStatus);
        self::assertEquals($startedAt, $round->stopwatchStartedAt);
        self::assertEquals($startedAt->modify('+20 minutes'), $round->stopwatchStoppedAt);
    }

    /**
     * In person a Stop is a pause - Start resumes it exactly as before: the start moves forward by the pause
     */
    public function testAStoppedInPersonRoundIsResumed(): void
    {
        $startedAt = new DateTimeImmutable('2026-11-10 18:00:00', new DateTimeZone('UTC'));
        $round = $this->competitionRoundRepository->get(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        $round->startStopwatch($startedAt);
        $round->stopStopwatch($startedAt->modify('+20 minutes'));

        $this->handlerAt($startedAt->modify('+25 minutes'))(new StartRoundStopwatch(roundId: CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION));

        self::assertSame('running', $round->stopwatchStatus);
        self::assertEquals($startedAt->modify('+5 minutes'), $round->stopwatchStartedAt);
        self::assertNull($round->stopwatchStoppedAt);
    }

    /**
     * The clock starts at the whole second nearest to the press - never at one still ahead - and resumes from the press,
     * however long the request took
     */
    public function testTheClockCountsFromThePressOfTheButton(): void
    {
        $roundId = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;
        $round = $this->competitionRoundRepository->get($roundId);
        $at = static fn (string $time): DateTimeImmutable => new DateTimeImmutable('2026-11-10 ' . $time, new DateTimeZone('UTC'));

        foreach (
            [
            ['18:00:00.300', '18:00:02.100', '18:00:00'],
            ['18:00:00.700', '18:00:02.100', '18:00:01'],
            ['18:00:00.700', '18:00:00.900', '18:00:00'],
            ] as [$click, $handled, $expected]
        ) {
            $round->resetStopwatch();
            $this->handlerAt($at($handled))(new StartRoundStopwatch($roundId, clickedAt: $at($click)));
            self::assertEquals($at($expected), $round->stopwatchStartedAt, $click . ' handled at ' . $handled);
        }

        $round->stopStopwatch($at('18:10:00.200'));
        $this->handlerAt($at('18:15:03.400'))(new StartRoundStopwatch($roundId, clickedAt: $at('18:15:00.900')));
        self::assertEquals($at('18:05:00'), $round->stopwatchStartedAt, 'paused for five minutes');
    }

    private function handlerAt(DateTimeImmutable $now): StartRoundStopwatchHandler
    {
        return new StartRoundStopwatchHandler(
            $this->competitionRoundRepository,
            self::getContainer()->get(OnlineRoundRepository::class),
            new MockClock($now),
            self::getContainer()->get(RoundStopwatchReveal::class),
        );
    }
}
