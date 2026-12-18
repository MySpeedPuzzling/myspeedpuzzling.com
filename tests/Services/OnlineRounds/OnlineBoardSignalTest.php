<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use SpeedPuzzling\Web\EventSubscriber\OnlineRoundPublishedLiveUpdates;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Query\GetRoundsWithOnlineTiming;
use SpeedPuzzling\Web\Results\OnlineRoundPublishedByItself;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoardSignal;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The live board's signal (venue-parts.md §2, OnlineBoardSignal): `online.board` with no data on the round's public
 * stopwatch topic, the cached board forgotten first - from every write path of official results (OfficialResultsLiveUpdates:
 * the results desk, the review, automatic confirmations and withdrawals, publish and unpublish), the participants sheet
 * (every online round of the event), the publishing by itself (after the worker's commit); never for a round without
 * online timing; a hub that is down is logged, never thrown.
 */
final class OnlineBoardSignalTest extends KernelTestCase
{
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    private NullMercureHub $hub;

    protected function setUp(): void
    {
        self::bootKernel();
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $this->hub = $hub;
        $this->hub->reset();
    }

    public function testEveryWriteOfOfficialResultsOfAnOnlineRoundSignalsTheBoard(): void
    {
        $liveUpdates = self::getContainer()->get(OfficialResultsLiveUpdates::class);

        $liveUpdates->entriesChanged(self::ROUND, [RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED)->toString()]);
        self::assertSame([self::ROUND], $this->signalledRounds(), 'a result typed, confirmed or withdrawn');

        $liveUpdates->refresh(strtoupper(self::ROUND));
        self::assertSame([self::ROUND], $this->signalledRounds(), 'a refresh of the whole round (advance, sheet, review)');

        $liveUpdates->roundChanged(self::ROUND);
        self::assertSame([self::ROUND], $this->signalledRounds(), 'publish, unpublish');

        // A round without online timing: no signal
        $liveUpdates->roundChanged(OfficialResultsFixture::ROUND_FINAL);
        self::assertSame([], $this->signalledRounds());
    }

    public function testTheSheetSignalsEveryOnlineRoundOfTheEvent(): void
    {
        $signal = self::getContainer()->get(OnlineBoardSignal::class);
        $expected = self::getContainer()->get(GetRoundsWithOnlineTiming::class)->ofCompetition(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertContains(self::ROUND, $expected);

        $signal->eventChanged(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertEqualsCanonicalizing($expected, $this->signalledRounds());

        $signal->eventChanged(OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        self::assertSame([], $this->signalledRounds());
    }

    public function testThePublishingByItselfTellsThePagesAfterTheWorkersCommit(): void
    {
        $subscriber = self::getContainer()->get(OnlineRoundPublishedLiveUpdates::class);
        $message = new PublishOnlineRoundWhenDone(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, self::ROUND, 1);

        // Asked, not published: nothing
        $subscriber->onHandled(new WorkerMessageHandledEvent(new Envelope($message, [new HandledStamp(null, 'handler')]), 'async'));
        self::assertSame([], $this->hub->getPublishedUpdates());

        $published = new OnlineRoundPublishedByItself(self::ROUND, picturesCameOut: false);
        $subscriber->onHandled(new WorkerMessageHandledEvent(new Envelope($message, [new HandledStamp($published, 'handler')]), 'async'));
        self::assertSame([self::ROUND], $this->signalledRounds());
    }

    public function testTheCachedBoardIsForgottenAndAHubThatIsDownIsOnlyLogged(): void
    {
        $board = self::getContainer()->get(OnlineBoard::class);
        $logger = new InMemoryLogger();
        $signal = new OnlineBoardSignal($this->hub, $board, self::getContainer()->get(GetRoundsWithOnlineTiming::class), $logger);
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');
        $board->of(self::ROUND);
        $debugData->reset();
        $board->of(self::ROUND);
        self::assertSame(0, self::statementCount($debugData), 'kept');

        $this->hub->failWith(new \RuntimeException('hub down'));
        $signal->changed(self::ROUND);
        $this->hub->failWith(null);

        self::assertTrue($logger->hasRecord('warning', 'live board'));
        // Forgotten all the same: the next page's read computes it again
        $board->of(self::ROUND);
        self::assertSame(2, self::statementCount($debugData));
    }

    private static function statementCount(DebugDataHolder $debugData): int
    {
        $count = 0;

        foreach ($debugData->getData() as $queries) {
            $count += is_array($queries) ? count($queries) : 0;
        }

        return $count;
    }

    /**
     * The rounds signalled since the last look - each one data-free and public on its stopwatch topic
     *
     * @return list<string>
     */
    private function signalledRounds(): array
    {
        $rounds = [];

        foreach ($this->hub->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (!is_array($data) || ($data['type'] ?? null) !== OnlineBoardSignal::MESSAGE_TYPE) {
                continue;
            }

            self::assertIsString($data['roundId']);
            self::assertSame(['type', 'roundId'], array_keys($data));
            self::assertSame([OfficialResultsSubscription::stopwatchTopic($data['roundId'])], $update->getTopics());
            self::assertFalse($update->isPrivate());
            $rounds[] = $data['roundId'];
        }

        $this->hub->reset();

        return $rounds;
    }
}
