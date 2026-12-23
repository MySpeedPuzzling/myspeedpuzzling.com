<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\MessageHandler\PublishOnlineRoundWhenDoneHandler;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineRoundPublishedByItself;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundDecided;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A venue round publishes its official results by itself (docs/features/online-competitions/venue-parts.md §2
 * "Publishing", PublishOnlineRoundWhenDoneHandler): once the time-up questions had their 5 minutes and nothing waits for
 * a host - at the latest 30 minutes after the end; never in review mode, never with the
 * switch off, never again after a host unpublished, never for an end that is not the round's any more. The first ask
 * is queued with the round's end, and when the switch is turned on after it.
 *
 * @phpstan-import-type OnlineBoardAnswer from OnlineBoard
 */
final class PublishOnlineRoundWhenDoneHandlerTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->transport()->reset();
    }

    /**
     * @return iterable<string, array{0: null|OnlineBoardAnswer, 1: int, 2: bool}>
     */
    public static function rules(): iterable
    {
        $board = static fn (array $states, int $total, int $puzzling, int $unfinished = 0): array => [
            'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            'asOfMs' => 0,
            'status' => 'ended',
            'review' => false,
            'counts' => ['total' => $total, 'ready' => 0, 'joined' => 0, 'finished' => count($states) - $unfinished, 'unfinished' => $unfinished, 'puzzling' => $puzzling],
            'unit' => 'people',
            'rows' => array_map(static fn (string $state): array => ['ids' => [], 'state' => $state, 'place' => null, 'seconds' => null, 'pieces' => null], $states),
            'didNotStart' => [],
        ];

        yield 'everybody official: the time-up questions first all the same' => [$board(['official', 'official'], 2, 0), 299_999, false];
        yield 'everybody official after 5 minutes' => [$board(['official', 'official'], 2, 0), 300_000, true];
        yield 'somebody silent after 5 minutes' => [$board(['official'], 2, 1), 300_000, true];
        yield 'a result just now waits for its confirmation' => [$board(['official', 'just_now'], 2, 0), 600_000, false];
        yield 'a result a host removed is decided' => [$board(['official', 'no_result'], 2, 0), 300_000, true];
        yield 'waiting for the host' => [$board(['waiting'], 1, 0), 29 * 60_000, false];
        yield 'pieces not official yet' => [$board(['unfinished'], 1, 0, unfinished: 1), 600_000, false];
        yield 'waiting at 30 minutes: published all the same' => [$board(['waiting'], 1, 0), 30 * 60_000, true];
        yield 'no board' => [null, 600_000, false];
        yield 'no board at 30 minutes' => [null, 30 * 60_000, true];
    }

    /**
     * @param null|OnlineBoardAnswer $board
     */
    #[DataProvider('rules')]
    public function testTheRule(null|array $board, int $sinceEndMs, bool $publishes): void
    {
        self::assertSame($publishes, PublishOnlineRoundWhenDoneHandler::mayPublish($board, $sinceEndMs));
    }

    public function testItAsksEveryTwoMinutesAndAtTheMomentsTheRuleChanges(): void
    {
        self::assertSame(120_000, PublishOnlineRoundWhenDoneHandler::nextAskInMs(45_000));
        self::assertSame(300_000 - 200_000, PublishOnlineRoundWhenDoneHandler::nextAskInMs(200_000));
        self::assertSame(120_000, PublishOnlineRoundWhenDoneHandler::nextAskInMs(300_000));
        self::assertSame(1_800_000 - 1_750_000, PublishOnlineRoundWhenDoneHandler::nextAskInMs(1_750_000));
    }

    public function testEveryResultOfficialPublishesTheRoundOnceTheTimeUpQuestionsHadTheirFiveMinutes(): void
    {
        $endsAtMs = $this->endedRound(endedSecondsAgo: 300);
        $this->official(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(800));
        $this->official(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(900));

        $published = $this->ask($endsAtMs);

        self::assertInstanceOf(OnlineRoundPublishedByItself::class, $published);
        self::assertSame(self::ROUND, $published->roundId);
        self::assertFalse($published->picturesCameOut);
        self::assertNotNull($this->publishedAt());
        self::assertSame([], $this->queued());
    }

    public function testSomebodySilentWaitsForTheTimeUpQuestionsThenThePublishComes(): void
    {
        $endsAtMs = $this->endedRound(endedSecondsAgo: 60);
        $this->official(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(800));

        self::assertNull($this->ask($endsAtMs));
        self::assertNull($this->publishedAt());
        $queued = $this->queued();
        self::assertCount(1, $queued);
        $ask = $queued[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $ask);
        self::assertSame($endsAtMs, $ask->endsAtMs);
        self::assertSame(120_000, $queued[0]->last(DelayStamp::class)?->getDelay());

        // 4 minutes after the end: the next ask is the end of the time-up questions, not 2 minutes later
        $this->transport()->reset();
        $this->endedAgo(240);
        self::assertNull($this->ask($this->endsAtMs()));
        self::assertSame(60_000, $this->queued()[0]->last(DelayStamp::class)?->getDelay());

        $this->transport()->reset();
        $this->endedAgo(300);
        self::assertInstanceOf(OnlineRoundPublishedByItself::class, $this->ask($this->endsAtMs()));
        self::assertNotNull($this->publishedAt());
    }

    public function testAResultWaitingForTheHostHoldsThePublishUntilThirtyMinutes(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $this->onlineRoundEntity()->changePublishing(true);
        $this->entityManager()->flush();
        $startMs = $this->startOnlineRound(3000);
        // A late Done: a host decides
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_000_000, $startMs + 1_030_000);
        $this->official(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(900));
        $this->endOnlineRound(29 * 60);
        $endsAtMs = $this->endsAtMs();

        self::assertSame('waiting', self::getContainer()->get(OnlineBoard::class)->fresh(self::ROUND)['rows'][1]['state'] ?? null);
        self::assertNull($this->ask($endsAtMs));
        self::assertSame(60_000, $this->queued()[0]->last(DelayStamp::class)?->getDelay(), 'the next ask is the last chance');

        $this->endedAgo(30 * 60);
        // Somebody who is no host (a league's manager) has no last chance: what waits is the hosts' to decide
        self::assertFalse(self::getContainer()->get(OnlineRoundDecided::class)->check($this->onlineRound()));
        self::assertInstanceOf(OnlineRoundPublishedByItself::class, $this->ask($this->endsAtMs()));
        self::assertNotNull($this->publishedAt());
    }

    public function testNeverInReviewModeWithTheSwitchOffAfterAHostUnpublishedOrForAnotherEnd(): void
    {
        $endsAtMs = $this->endedRound(endedSecondsAgo: 31 * 60);

        $this->mode(OnlineConfirmation::Review);
        self::assertNull($this->ask($endsAtMs), 'review mode');
        $this->mode(OnlineConfirmation::Automatic);

        $this->onlineRoundEntity()->changePublishing(false);
        $this->entityManager()->flush();
        self::assertNull($this->ask($endsAtMs), 'switch off');
        $this->onlineRoundEntity()->changePublishing(true);
        $this->entityManager()->flush();

        self::assertNull($this->ask($endsAtMs - 1000), 'an end that is not the round\'s');
        self::assertNull($this->publishedAt());
        self::assertSame([], $this->queued(), 'a stopped chain asks nothing more');

        $round = $this->onlineRound();
        $round->publishResults(TestClock::now());
        $round->unpublishResults();
        $this->entityManager()->flush();
        self::assertNull($this->ask($endsAtMs), 'the host unpublished');
        self::assertNull($this->publishedAt());
    }

    public function testTheEndOfTheRoundQueuesTheFirstAskAndTurningTheSwitchOnAfterItToo(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $this->onlineRoundEntity()->changePublishing(true);
        $this->entityManager()->flush();
        $this->startOnlineRound(600);
        $this->transport()->reset();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StopRoundStopwatch(self::ROUND));
        $asks = $this->queued();
        self::assertCount(1, $asks);
        $ask = $asks[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $ask);
        self::assertSame($this->endsAtMs(), $ask->endsAtMs);
        self::assertSame(PublishOnlineRoundWhenDoneHandler::TIME_UP_QUESTIONS_MS, $asks[0]->last(DelayStamp::class)?->getDelay(), 'never before the time-up questions had their time');
        self::assertSame(CompetitionParticipantsLock::key(self::COMPETITION), $ask->lockKey());

        // The switch off, then on again after the end: asked from now on
        $this->onlineRoundEntity()->changePublishing(false);
        $this->entityManager()->flush();
        $this->transport()->reset();
        $this->saveSettings(publishesItself: true);
        self::assertCount(1, $this->queued());

        // Saving the settings again with it on asks nothing more
        $this->transport()->reset();
        $this->saveSettings(publishesItself: true);
        self::assertSame([], $this->queued());
    }

    /**
     * The organiser lengthens the time limit of a running round: its end moves, so the round's safety net and its first
     * ask are planned again for the new end - the ask planned for the old end stops at once, and without a new one the
     * round would never publish itself, not even at 30 minutes
     */
    public function testAChangedTimeLimitPlansTheFirstAskForTheNewEnd(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $this->onlineRoundEntity()->changePublishing(true);
        $this->entityManager()->flush();
        $this->startOnlineRound(600);
        $oldEndsAtMs = $this->endsAtMs();
        $round = $this->onlineRound();
        $limit = $round->minutesLimit;
        self::assertNotNull($limit);
        $this->transport()->reset();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditCompetitionRound(
            roundId: self::ROUND,
            competitionId: self::COMPETITION,
            name: $round->name,
            minutesLimit: $limit + 15,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
            resultsLink: $round->resultsLink,
        ));
        $this->entityManager()->clear();

        $newEndsAtMs = $this->endsAtMs();
        self::assertSame($oldEndsAtMs + 15 * 60_000, $newEndsAtMs);
        $asks = $this->queued();
        self::assertCount(1, $asks);
        $ask = $asks[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $ask);
        self::assertSame($newEndsAtMs, $ask->endsAtMs);
        self::assertSame(
            $newEndsAtMs + PublishOnlineRoundWhenDoneHandler::TIME_UP_QUESTIONS_MS - RoundClock::milliseconds(TestClock::now()),
            $asks[0]->last(DelayStamp::class)?->getDelay(),
        );
        self::assertCount(1, array_filter([...$this->transport()->getSent()], static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof AutoConfirmOnlineRound), 'the safety net follows the new end too');

        // A limit saved unchanged plans nothing
        $this->transport()->reset();
        $round = $this->onlineRound();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditCompetitionRound(
            roundId: self::ROUND,
            competitionId: self::COMPETITION,
            name: $round->name,
            minutesLimit: $limit + 15,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
            resultsLink: $round->resultsLink,
        ));
        self::assertSame([], $this->queued());
    }

    /**
     * A round of a venue's event publishes itself unless the host turns it off (venue-parts.md §2): a new round's online
     * timing comes with the switch on when its organisation has a venue - off for any other event
     */
    public function testARoundOfAVenuesEventPublishesItselfByDefault(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $publishes = static fn (string $roundId): mixed => $database->fetchOne('SELECT publishes_itself FROM online_round WHERE round_id = :round', ['round' => $roundId]);

        $withoutVenue = OnlineVenueScene::addSecondRound($database, $bus, []);
        self::assertFalse($publishes($withoutVenue));

        OnlineVenueScene::build($database, $bus);
        $database->executeStatement("UPDATE competition_round SET slug = 'a-third-round' WHERE id = :id", ['id' => $withoutVenue]);
        // The event was loaded before the scene put it under the organisation by SQL
        $this->entityManager()->clear();
        $atTheVenue = OnlineVenueScene::addSecondRound($database, $bus, []);
        self::assertTrue($publishes($atTheVenue));
        self::assertFalse($publishes($withoutVenue), 'an existing round keeps its switch');
    }

    /**
     * The fixture's round in automatic mode with the switch on, ended $endedSecondsAgo ago - its end in epoch ms
     */
    private function endedRound(int $endedSecondsAgo): int
    {
        $this->mode(OnlineConfirmation::Automatic);
        $this->onlineRoundEntity()->changePublishing(true);
        $this->entityManager()->flush();
        $this->startOnlineRound($endedSecondsAgo + 1200);
        $this->endOnlineRound($endedSecondsAgo);

        return $this->endsAtMs();
    }

    /**
     * The round's end moved to $secondsAgo ago (time passing for the test - the clock stands still)
     */
    private function endedAgo(int $secondsAgo): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET stopwatch_stopped_at = :at WHERE id = :id',
            ['at' => TestClock::now()->modify("-{$secondsAgo} seconds")->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        $this->entityManager()->clear();
    }

    private function endsAtMs(): int
    {
        $endsAtMs = RoundClock::fromRound($this->onlineRound(), TestClock::now())->endsAtMs;
        assert($endsAtMs !== null);

        return $endsAtMs;
    }

    private function ask(int $endsAtMs): null|OnlineRoundPublishedByItself
    {
        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new PublishOnlineRoundWhenDone(self::COMPETITION, self::ROUND, $endsAtMs),
            [new ReceivedStamp('async')],
        );
        $this->entityManager()->clear();
        $result = $envelope->last(HandledStamp::class)?->getResult();

        return $result instanceof OnlineRoundPublishedByItself ? $result : null;
    }

    /**
     * @return list<Envelope>
     */
    private function queued(): array
    {
        return array_values(array_filter(
            [...$this->transport()->getSent()],
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof PublishOnlineRoundWhenDone,
        ));
    }

    private function publishedAt(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT results_published_at FROM competition_round WHERE id = :id', ['id' => self::ROUND]);
    }

    private function onlineRoundEntity(): OnlineRound
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);

        return $onlineRound;
    }

    private function mode(OnlineConfirmation $confirmation): void
    {
        $this->onlineRoundEntity()->changeTimingMode(OnlineCameraMode::None, $confirmation);
        $this->entityManager()->flush();
    }

    private function saveSettings(bool $publishesItself): void
    {
        $onlineRound = $this->onlineRoundEntity();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new UpdateOnlineRoundSettings(
            roundId: self::ROUND,
            detectionMode: $onlineRound->detectionMode,
            videoEnabled: $onlineRound->videoEnabled,
            participantsSeeEachOther: $onlineRound->participantsSeeEachOther,
            studioEnabled: $onlineRound->studioEnabled,
            recordingEnabled: $onlineRound->recordingEnabled,
            unfinishedMeasure: $onlineRound->unfinishedMeasure,
            missingPieceRule: $onlineRound->missingPieceRule,
            publishesItself: $publishesItself,
        ));
        $this->entityManager()->clear();
    }

    private function official(string $entryId, RoundEntryResult $result): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound($entryId),
                field: RoundResultField::Result,
                from: RoundEntryResult::none(),
                to: $result,
            )],
        ));
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
