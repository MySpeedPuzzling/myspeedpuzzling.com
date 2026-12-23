<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Extra time on the server (docs/features/online-competitions/extra-time.md, Jan 2026-12-23): a finish in it counts with
 * its full time and the mark; who kept going and did not finish ranks after everybody who stopped at the limit (a stop
 * within 2 minutes after it counts as at it); the confirmation and publishing wait for its end, with no host page open.
 * With the setting off nothing changes.
 *
 * The fixture's round has a 60-minute limit; the test clock stands still, so a round "started 65 minutes ago" is 5
 * minutes into its extra time.
 */
final class ExtraTimeTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::ENTRY_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::ENTRY_ANONYMOUS;
    private const int LIMIT_MS = 3_600_000;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->transport()->reset();
    }

    public function testAFinishInTheExtraTimeCountsMarkedAndRanksAfterTheFinishesInTime(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(65 * 60);
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $startMs + self::LIMIT_MS + 120_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $startMs + self::LIMIT_MS - 60_000);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([3720, true], $this->official(self::OLIVIA));
        self::assertSame([3540, false], $this->official(self::ARTHUR));

        $entries = $this->deskEntries();
        self::assertSame(2, $entries[self::OLIVIA]->rank);
        self::assertSame(1, $entries[self::ARTHUR]->rank);
        $json = $this->json($entries[self::OLIVIA]);
        self::assertTrue($json['inExtraTime'] ?? null);
        self::assertSame(['seconds' => 3720], $json['result'], 'The result keeps its one-key wire format');
        self::assertArrayNotHasKey('inExtraTime', $this->json($entries[self::ARTHUR]));
    }

    public function testAStopWithinTwoMinutesAfterTheLimitRanksBeforeKeepingGoing(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        // Olivia stopped 1:59 after the limit, Arthur 2:01 after it - and placed more pieces
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 119_000, 300);
        $this->stopped($this->onlineEntryOf(self::ARTHUR), $limitMs + 121_000, 400);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([300, false], $this->officialPieces(self::OLIVIA));
        self::assertSame([400, true], $this->officialPieces(self::ARTHUR));

        $entries = $this->deskEntries();
        self::assertSame(1, $entries[self::OLIVIA]->rank);
        self::assertSame(2, $entries[self::ARTHUR]->rank, 'Keeping going never passes somebody who stopped');
    }

    public function testATakenBackStopAndNoStopAtAllMeanKeepingGoing(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $olivia = $this->onlineEntryOf(self::OLIVIA);
        $stopId = $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 10_000);
        $this->phoneEvent($olivia, OnlineEventType::TimeUpStoppedUndone, $limitMs + 20_000, ['eventId' => $stopId]);
        $this->reportPieces($olivia, $limitMs + 600_000, 300);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([300, true], $this->officialPieces(self::OLIVIA));
    }

    public function testTheEndOfTheExtraTimeIsPlannedOnTheServer(): void
    {
        $onlineRound = $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(30 * 60);
        $nowMs = TestClock::timestamp() * 1000;

        self::getContainer()->get(OnlineRoundEndSafetyNet::class)->plan($onlineRound, TestClock::now());

        // The safety net at the limit as ever, and once more at the end of the extra time
        self::assertSame(
            [$startMs + self::LIMIT_MS - $nowMs + OnlineAutoConfirmTiming::DELAY_MS, $startMs + self::LIMIT_MS + 600_000 - $nowMs + OnlineAutoConfirmTiming::DELAY_MS],
            array_map(static fn (Envelope $envelope): null|int => $envelope->last(DelayStamp::class)?->getDelay(), $this->queued(AutoConfirmOnlineRound::class)),
        );

        // Publishing by itself counts from the end of the extra time
        $publishing = $this->queued(PublishOnlineRoundWhenDone::class);
        self::assertCount(1, $publishing);
        $message = $publishing[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $message);
        self::assertSame($startMs + self::LIMIT_MS + 600_000, $message->endsAtMs);
    }

    public function testTheRoundPublishesItselfAfterTheExtraTimeWithNoHost(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(76 * 60);
        $extraEndMs = $startMs + self::LIMIT_MS + 600_000;
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $startMs + self::LIMIT_MS + 300_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $startMs + self::LIMIT_MS - 300_000);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        // An ask for the limit is not the round's end any more
        self::assertNull($this->publish($startMs + self::LIMIT_MS));
        self::assertNull($this->publishedAt());

        self::assertNotNull($this->publish($extraEndMs));
        self::assertNotNull($this->publishedAt());
    }

    public function testNothingIsPublishedDuringTheExtraTime(): void
    {
        $this->setUpRound(extraMinutes: 30, publishesItself: true);
        $startMs = $this->startOnlineRound(80 * 60);
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $startMs + self::LIMIT_MS - 300_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $startMs + self::LIMIT_MS - 200_000);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertNull($this->publish($startMs + self::LIMIT_MS + 1_800_000));
        self::assertNull($this->publish($startMs + self::LIMIT_MS));
        self::assertNull($this->publishedAt());
    }

    public function testWithTheSettingOffNothingChanges(): void
    {
        $onlineRound = $this->setUpRound(extraMinutes: null, publishesItself: true);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        // A tap after the limit does not count, the pieces are never marked
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $limitMs + 120_000);
        $this->stopped($this->onlineEntryOf(self::ARTHUR), $limitMs + 600_000, 400);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([null, false], $this->official(self::OLIVIA));
        self::assertSame([400, false], $this->officialPieces(self::ARTHUR));
        self::assertArrayNotHasKey('inExtraTime', $this->json($this->deskEntries()[self::ARTHUR]));

        $this->transport()->reset();
        self::getContainer()->get(OnlineRoundEndSafetyNet::class)->plan($onlineRound, TestClock::now());
        self::assertCount(1, $this->queued(AutoConfirmOnlineRound::class));
        $publishing = $this->queued(PublishOnlineRoundWhenDone::class)[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $publishing);
        self::assertSame($limitMs, $publishing->endsAtMs);
    }

    public function testTheMarkGoesWithARankedResultOnly(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $olivia = RoundEntryRef::participantRound(self::OLIVIA);

        // Nothing to mark yet
        $refused = $this->record([$this->change($olivia, RoundResultField::ExtraTime, false, true)]);
        self::assertSame(RoundResultChangeStatus::Rejected, $refused->outcomes[0]->status);
        self::assertSame('extra_time_no_result', $refused->outcomes[0]->reason);

        // A result and its mark in one group, kept on a correction of the time
        $this->record([
            $this->change($olivia, RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(3700)),
            $this->change($olivia, RoundResultField::ExtraTime, false, true),
        ]);
        self::assertSame([3700, true], $this->official(self::OLIVIA));
        $this->record([$this->change($olivia, RoundResultField::Result, RoundEntryResult::finished(3700), RoundEntryResult::finished(3710))]);
        self::assertSame([3710, true], $this->official(self::OLIVIA));

        // Did not start drops it
        $this->record([$this->change($olivia, RoundResultField::Result, RoundEntryResult::finished(3710), RoundEntryResult::didNotStart())]);
        self::assertFalse($this->mark(self::OLIVIA));

        // A desk switch off and on
        $this->record([$this->change($olivia, RoundResultField::Result, RoundEntryResult::didNotStart(), RoundEntryResult::unfinished(200))]);
        self::assertFalse($this->mark(self::OLIVIA));
        $this->record([$this->change($olivia, RoundResultField::ExtraTime, false, true)]);
        self::assertSame([200, true], $this->officialPieces(self::OLIVIA));
        $this->record([$this->change($olivia, RoundResultField::ExtraTime, true, false)]);
        self::assertSame([200, false], $this->officialPieces(self::OLIVIA));
    }

    private function setUpRound(null|int $extraMinutes, bool $publishesItself = false): OnlineRound
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        // The simple timer: no pictures needed for the automatic confirmation
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $onlineRound->changeExtraTime($extraMinutes);
        $onlineRound->changePublishing($publishesItself);
        $this->entityManager()->flush();

        return $onlineRound;
    }

    /**
     * "I have not finished" at $atMs, the pieces right after
     */
    private function stopped(OnlineEntry $onlineEntry, int $atMs, int $placed): void
    {
        $this->phoneEvent($onlineEntry, OnlineEventType::TimeUpStopped, $atMs);
        $this->reportPieces($onlineEntry, $atMs + 15_000, $placed);
    }

    private function reportPieces(OnlineEntry $onlineEntry, int $atMs, int $placed): void
    {
        $this->phoneEvent($onlineEntry, OnlineEventType::TimeUpPieces, $atMs, ['pieces' => $placed, 'measure' => 'placed']);
        $onlineEntry->reportedPieces = $placed;
        $onlineEntry->reportedMeasure = OnlineUnfinishedMeasure::PiecesPlaced;
        $this->entityManager()->flush();
    }

    private function handle(AutoConfirmOnlineRound $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message, [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    private function publish(int $endsAtMs): mixed
    {
        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new PublishOnlineRoundWhenDone(self::COMPETITION, self::ROUND, $endsAtMs),
            [new ReceivedStamp('async')],
        );
        $this->entityManager()->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function publishedAt(): mixed
    {
        $publishedAt = self::getContainer()->get(Connection::class)->fetchOne('SELECT results_published_at FROM competition_round WHERE id = :id', ['id' => self::ROUND]);

        return $publishedAt === false ? null : $publishedAt;
    }

    /**
     * @param list<RoundResultChange> $changes
     */
    private function record(array $changes): RecordedRoundResults
    {
        $recorded = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: $changes,
        ))->last(HandledStamp::class)?->getResult();
        $this->entityManager()->clear();
        self::assertInstanceOf(RecordedRoundResults::class, $recorded);

        return $recorded;
    }

    private function change(RoundEntryRef $ref, RoundResultField $field, RoundEntryResult|bool $from, RoundEntryResult|bool $to): RoundResultChange
    {
        return RoundResultChange::forEntry(clientChangeId: Uuid::uuid7()->toString(), entry: $ref, field: $field, from: $from, to: $to);
    }

    /**
     * @return array{null|int, bool} seconds, the mark
     */
    private function official(string $entryId): array
    {
        $row = $this->row($entryId);

        return [$row['result_seconds'], $row['result_in_extra_time']];
    }

    /**
     * @return array{null|int, bool} pieces placed, the mark
     */
    private function officialPieces(string $entryId): array
    {
        $row = $this->row($entryId);

        return [$row['result_pieces_placed'], $row['result_in_extra_time']];
    }

    private function mark(string $entryId): bool
    {
        return $this->row($entryId)['result_in_extra_time'];
    }

    /**
     * @return array{result_seconds: null|int, result_pieces_placed: null|int, result_in_extra_time: bool}
     */
    private function row(string $entryId): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT result_seconds, result_pieces_placed, result_in_extra_time FROM competition_participant_round WHERE id = :id',
            ['id' => $entryId],
        );
        assert(is_array($row));

        /** @var array{result_seconds: null|int, result_pieces_placed: null|int, result_in_extra_time: bool} $row */
        return $row;
    }

    /**
     * @return array<string, RoundResultEntry> by entry id
     */
    private function deskEntries(): array
    {
        $this->entityManager()->clear();
        $entries = [];

        foreach (self::getContainer()->get(GetRoundResultEntries::class)->byRefs(self::ROUND, [RoundEntryRef::participantRound(self::OLIVIA)->toString(), RoundEntryRef::participantRound(self::ARTHUR)->toString()]) as $entry) {
            $entries[$entry->ref->id] = $entry;
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(RoundResultEntry $entry): array
    {
        $json = json_decode((string) json_encode($entry), true);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return $json;
    }

    /**
     * @param class-string $class
     *
     * @return list<Envelope>
     */
    private function queued(string $class): array
    {
        return array_values(array_filter(
            [...$this->transport()->getSent()],
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof $class,
        ));
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
