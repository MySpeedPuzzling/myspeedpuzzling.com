<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\OnlineEntryAlreadyConfirmed;
use SpeedPuzzling\Web\Exceptions\OnlineMediaConsentWithdrawn;
use SpeedPuzzling\Web\Exceptions\OnlineMediaPendingLimitReached;
use SpeedPuzzling\Web\Exceptions\OnlineMediaQuotaExceeded;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRefused;
use SpeedPuzzling\Web\Message\ChangeOnlineTimelapseConsent;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RegisterOnlineMedia;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\MessageHandler\VerifyOnlineMediaHandler;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Results\RecordedOnlineEntryEvents;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineEventInput;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * A time-lapse chunk (venue.md §5, RegisterOnlineMediaHandler): its own consent, only a camera round's run that is
 * still on or ended at most TIMELAPSE_AFTER_END_SECONDS ago - also after the result was confirmed - and its own limits,
 * apart from the evidence's.
 */
final class RegisterOnlineTimelapseChunkTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private const int MINUTES_LIMIT = 60;

    private EntityManagerInterface $entityManager;
    private MessageBusInterface $bus;

    protected function setUp(): void
    {
        // Offered (ONLINE_TIMELAPSE - its off side: ApiTimelapseControllerTest::testNothingOfItWhileItIsNotOffered())
        $this->overrideFeatureFlagEnv('ONLINE_TIMELAPSE', true);
        // The own bucket configured in full - without it the time-lapse counts as off (OnlineTimelapseSettings)
        foreach (['ONLINE_MEDIA_PRIMARY_ENDPOINT' => 'https://0123abcd.eu.r2.cloudflarestorage.com', 'ONLINE_MEDIA_PRIMARY_BUCKET' => 'venue-media', 'ONLINE_MEDIA_PRIMARY_ACCESS_KEY' => 'r2-key', 'ONLINE_MEDIA_PRIMARY_SECRET_KEY' => 'r2-secret'] as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testAChunkOfTheRunningRoundIsAnMjpegObjectOfItsRun(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();

        $media = $this->chunk($run, $run + 60_000);

        self::assertSame(OnlineMediaKind::TimelapseChunk, $media->kind);
        self::assertSame($run, $media->runStartedAtMs);
        self::assertStringEndsWith($media->id->toString() . '.mjpeg', $media->objectKey);
        self::assertSame('application/octet-stream', $media->contentType);
        // Only ever into the own bucket - never the site's
        self::assertSame(OnlineMediaStore::Dedicated, $media->store);

        // The seam for rendering (part G, PR 2): the chunks of an entry's run, in order
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            "SELECT id, run_started_at_ms FROM online_entry_media WHERE online_entry_id = :entry AND kind = 'timelapse_chunk' AND run_started_at_ms = :run ORDER BY taken_ms",
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run],
        );
        self::assertSame([['id' => $media->id->toString(), 'run_started_at_ms' => $run]], $rows);
    }

    /**
     * The last chunks arrive after Done - a confirmed result closes the evidence, never the time-lapse
     */
    public function testChunksAreTakenAfterTheResultIsConfirmedUntilHalfAnHourAfterTheEnd(): void
    {
        $run = $this->startRound(minutesAgo: self::MINUTES_LIMIT + 29);
        $this->switchOn();
        $this->confirmResult();

        $this->expectRefusal(OnlineEntryAlreadyConfirmed::class, fn () => $this->register(OnlineMediaKind::Periodic, 'image/jpeg', $run + 60_000, null));
        $this->chunk($run, $run + 60_000);

        // 31 minutes after the end (RegisterOnlineMediaHandler::TIMELAPSE_AFTER_END_SECONDS = 30 minutes): closed
        $run = $this->startRound(minutesAgo: self::MINUTES_LIMIT + 31);
        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run, $run + 60_000), OnlineTimelapseRefused::CLOSED);
    }

    /**
     * With extra time the run goes on after the limit (online-competitions/extra-time.md): chunks of it are taken until
     * half an hour after the extra time's end
     */
    public function testChunksRunOnThroughTheExtraTime(): void
    {
        $this->round()->resetStopwatch();
        $onlineRound = $this->entityManager->find(OnlineRound::class, OnlineRoundsFixture::ONLINE_ROUND_SOLO);
        self::assertNotNull($onlineRound);
        $onlineRound->changeExtraTime(15);
        $this->entityManager->flush();

        // 40 minutes after the limit, 25 after the extra time's end; the chunk is of its 10th minute
        $run = $this->startRound(minutesAgo: self::MINUTES_LIMIT + 40);
        $this->switchOn();

        $this->chunk($run, $run + (self::MINUTES_LIMIT + 10) * 60_000);
    }

    /**
     * The phone's report of an uploaded chunk on a confirmed entry after the round's end: its 20 frames' manifest (a
     * minute of pictures, not a burst's seconds) is kept, and the object is verified like any medium - what rendering
     * reads (venue.md §5 "Seam")
     */
    public function testAnUploadedChunkIsReportedWithItsFramesAndVerified(): void
    {
        $run = $this->startRound(minutesAgo: self::MINUTES_LIMIT + 5);
        $this->switchOn();
        $this->confirmResult();
        $chunk = $this->chunk($run, $run + 3_540_000);
        $manifest = [];

        for ($frame = 0; $frame < 20; $frame++) {
            $manifest[] = ['offset' => $frame * 120_000, 'length' => 120_000, 'captureMs' => $run + 3_540_000 + $frame * 3_000];
        }

        self::getContainer()->get(FakeOnlineMediaStorage::class)->upload($chunk, 2_400_000, 'application/octet-stream');
        $envelope = $this->bus->dispatch(new RecordOnlineEntryEvents(
            participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            deviceId: OnlineRoundsFixture::DEVICE_CONNECTED,
            events: [[
                'id' => Uuid::uuid7()->toString(),
                'type' => 'media.uploaded',
                'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
                'clientMs' => $run + 3_600_000 + 120_000,
                'offsetMs' => -3.25,
                'rttMs' => 22,
                'data' => ['mediaId' => $chunk->id->toString(), 'bytes' => 2_400_000, 'kind' => 'timelapse_chunk', 'manifest' => $manifest],
            ]],
        ));
        $recorded = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RecordedOnlineEntryEvents::class, $recorded);
        self::assertSame([], $recorded->refused);

        // The check is async (messenger.php): its handler as the worker calls it
        self::getContainer()->get(VerifyOnlineMediaHandler::class)(new VerifyOnlineMedia($chunk->id->toString()));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $stored = $this->entityManager->find(OnlineEntryMedia::class, $chunk->id->toString());
        self::assertNotNull($stored);
        self::assertSame($run + 3_600_000 + 120_000, $stored->uploadedAtMs);
        self::assertEquals($manifest, $stored->manifest, 'jsonb keeps the frames, not the order of their keys');
        self::assertSame(2_400_000, $stored->verifiedBytes);
    }

    /**
     * The worker reads a chunk by its manifest: one pointing past the object's signed size (here 20 bytes past it) is
     * no report of ours - refused, nothing kept (venue.md §5 "Limits of a hostile chunk")
     */
    public function testAManifestPastTheChunksSizeIsRefused(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();
        $chunk = $this->chunk($run, $run + 60_000);
        $manifest = [];

        for ($frame = 0; $frame < 20; $frame++) {
            $manifest[] = ['offset' => $frame * 120_001, 'length' => 120_001, 'captureMs' => $run + 60_000 + $frame * 3_000];
        }

        $eventId = Uuid::uuid7()->toString();
        $recorded = $this->bus->dispatch(new RecordOnlineEntryEvents(
            participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            deviceId: OnlineRoundsFixture::DEVICE_CONNECTED,
            events: [[
                'id' => $eventId,
                'type' => 'media.uploaded',
                'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
                'clientMs' => $run + 125_000,
                'offsetMs' => -3.25,
                'rttMs' => 22,
                'data' => ['mediaId' => $chunk->id->toString(), 'bytes' => 2_400_000, 'kind' => 'timelapse_chunk', 'manifest' => $manifest],
            ]],
        ))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(RecordedOnlineEntryEvents::class, $recorded);
        self::assertSame([['id' => $eventId, 'reason' => OnlineEventInput::INVALID_FIELDS]], $recorded->refused);
        $this->entityManager->clear();
        $stored = $this->entityManager->find(OnlineEntryMedia::class, $chunk->id->toString());
        self::assertNotNull($stored);
        self::assertNull($stored->manifest);
        self::assertNull($stored->uploadedAtMs);
    }

    /**
     * A Reset starts another time-lapse: a chunk of the run before, or of a round that has not started, is refused
     */
    public function testOnlyTheRunOnTheClockTakesChunks(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();

        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run - 600_000, $run + 60_000), OnlineTimelapseRefused::CLOSED);
        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run, $run - 1), OnlineTimelapseRefused::CLOSED);

        $this->round()->resetStopwatch();
        $this->entityManager->flush();
        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run, $run + 60_000), OnlineTimelapseRefused::CLOSED);
    }

    public function testNoChunkWithTheSwitchOffOrTheMediaConsentWithdrawn(): void
    {
        $run = $this->startRound(minutesAgo: 10);

        // Off until the person switches it on
        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run, $run + 60_000), OnlineTimelapseRefused::OFF);

        $this->switchOn();
        $this->bus->dispatch(new WithdrawOnlineMediaConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        $this->entityManager->clear();

        $this->expectRefusal(OnlineMediaConsentWithdrawn::class, fn () => $this->chunk($run, $run + 60_000));
        $participant = $this->entityManager->find(CompetitionParticipant::class, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNotNull($participant);
        self::assertFalse($participant->wantsOnlineTimelapse(), 'the switch says nothing while the consent is withdrawn');
    }

    /**
     * Only camera rounds film: a simple-timer round never takes a picture
     */
    public function testASimpleTimerRoundTakesNoChunk(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();
        $onlineRound = $this->entityManager->find(OnlineRound::class, OnlineRoundsFixture::ONLINE_ROUND_SOLO);
        self::assertNotNull($onlineRound);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->entityManager->flush();

        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run, $run + 60_000), OnlineTimelapseRefused::OFF);
    }

    /**
     * The time-lapse's own limits - a 3.5-hour round's 210 chunks fit - never the evidence's: chunks do not fill the
     * evidence's count, and evidence does not fill theirs
     */
    public function testTheTimelapseHasItsOwnLimits(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();

        // As many evidence rows as the evidence may have: chunks still go
        $this->insertMedia('periodic', OnlineEntryQuota::MAX_MEDIA_PER_ENTRY, 35_000, $run);
        $this->chunk($run, $run + 60_000);

        // As many chunks as a time-lapse may have: no more chunks, evidence is not held up by them
        $this->insertMedia('timelapse_chunk', OnlineEntryQuota::MAX_TIMELAPSE_CHUNKS_PER_ENTRY, 1_000, $run);
        $this->expectRefusal(OnlineMediaQuotaExceeded::class, fn () => $this->chunk($run, $run + 120_000));
    }

    /**
     * The own bucket set only in part (here: no bucket name): evidence never fails for it - it goes to the site's bucket
     * as before - and the time-lapse counts as off, so no chunk lands in the site's bucket
     */
    public function testAnOwnBucketSetOnlyInPartNeverStopsTheEvidence(): void
    {
        $this->overrideFeatureFlagEnvValue('ONLINE_MEDIA_PRIMARY_BUCKET', '');
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();

        $photo = $this->register(OnlineMediaKind::Periodic, 'image/jpeg', $run + 60_000, null);

        self::assertSame(OnlineMediaStore::Primary, $photo->store);
        $this->expectRefusal(OnlineTimelapseRefused::class, fn () => $this->chunk($run, $run + 90_000), OnlineTimelapseRefused::OFF);
    }

    /**
     * A chunk the phone gave up and asks a fresh URL for (its `previousFailure`) is one chunk, not two: the old row is
     * abandoned and counts no more against the chunks' number - its bytes still do, so the byte cap bounds the retries
     */
    public function testAChunkSentAgainIsCountedOnce(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();
        $this->insertMedia('timelapse_chunk', OnlineEntryQuota::MAX_TIMELAPSE_CHUNKS_PER_ENTRY - 1, 1_000, $run);
        $first = $this->chunk($run, $run + 60_000);

        $again = $this->register(OnlineMediaKind::TimelapseChunk, 'application/octet-stream', $run + 60_000, $run, 2_400_000, supersededMediaId: $first->id->toString());

        $this->entityManager->clear();
        $old = $this->entityManager->find(OnlineEntryMedia::class, $first->id->toString());
        self::assertNotNull($old?->abandonedAt);
        self::assertFalse($again->id->equals($first->id));

        // Now at the limit of chunks (the abandoned one not counted)
        $this->expectRefusal(OnlineMediaQuotaExceeded::class, fn () => $this->chunk($run, $run + 120_000));
    }

    /**
     * Retries (abandoned chunks) count toward neither the chunks nor the 1 GiB, so a bad uplink never ends a time-lapse
     * by its byte cap - but they have a cap of their own (their objects may have arrived)
     */
    public function testRetriesNeverEatTheByteCapButHaveTheirOwn(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();

        // Over 1 GiB of given-up chunks: a chunk still goes
        $this->insertMedia('timelapse_chunk', 150, 7 * 1024 * 1024, $run, uploaded: false, abandoned: true);
        $this->chunk($run, $run + 60_000);

        // As many retries as an entry may have: no more chunks
        $this->insertMedia('timelapse_chunk', OnlineEntryQuota::MAX_TIMELAPSE_RETRIES_PER_ENTRY - 150, 1_000, $run, uploaded: false, abandoned: true);
        $this->expectRefusal(OnlineMediaQuotaExceeded::class, fn () => $this->chunk($run, $run + 120_000));
    }

    public function testTooManyChunksWaitingForTheirUploadWaitAWhile(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();

        $this->insertMedia('timelapse_chunk', OnlineEntryQuota::MAX_PENDING_TIMELAPSE_CHUNKS_PER_ENTRY, 2_400_000, $run, uploaded: false);
        $this->expectRefusal(OnlineMediaPendingLimitReached::class, fn () => $this->chunk($run, $run + 60_000));

        // The evidence's own pending count is not touched by them
        $this->register(OnlineMediaKind::Periodic, 'image/jpeg', $run + 60_000, null);
    }

    // ---- helpers

    /**
     * Starts the fixture round's stopwatch `minutesAgo` before now (a 60-minute round) - its run
     */
    private function startRound(int $minutesAgo): int
    {
        $round = $this->round();
        $round->resetStopwatch();
        $round->startStopwatch(TestClock::now()->modify(sprintf('-%d minutes', $minutesAgo)), onlineTiming: true);
        $this->entityManager->flush();

        self::assertSame(self::MINUTES_LIMIT, $round->minutesLimit);
        self::assertNotNull($round->stopwatchStartedAt);

        return $round->stopwatchStartedAt->getTimestamp() * 1000;
    }

    private function round(): CompetitionRound
    {
        $round = $this->entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);

        return $round;
    }

    private function switchOn(): void
    {
        $this->bus->dispatch(new ChangeOnlineTimelapseConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED, true));
    }

    private function confirmResult(): void
    {
        $onlineEntry = $this->entityManager->find(OnlineEntry::class, OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED);
        $reviewer = $this->entityManager->find(Player::class, PlayerFixture::PLAYER_ADMIN);
        self::assertNotNull($onlineEntry);
        self::assertNotNull($reviewer);
        $onlineEntry->confirm(1_792_002_832_345, OnlineConfirmedSource::Button, $reviewer, TestClock::now());
        $this->entityManager->flush();
    }

    private function chunk(int $run, int $takenMs): OnlineEntryMedia
    {
        return $this->register(OnlineMediaKind::TimelapseChunk, 'application/octet-stream', $takenMs, $run, 2_400_000);
    }

    private function register(OnlineMediaKind $kind, string $contentType, int $takenMs, null|int $run, int $bytes = 35_000, null|string $supersededMediaId = null): OnlineEntryMedia
    {
        $envelope = $this->bus->dispatch(new RegisterOnlineMedia(
            mediaId: Uuid::uuid7()->toString(),
            participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            deviceId: OnlineRoundsFixture::DEVICE_CONNECTED,
            kind: $kind,
            takenMs: $takenMs,
            bytes: $bytes,
            contentType: $contentType,
            relatedEventId: null,
            supersededMediaId: $supersededMediaId,
            runStartedAtMs: $run,
        ));

        $media = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(OnlineEntryMedia::class, $media);

        return $media;
    }

    /**
     * @param class-string<Throwable> $expected
     * @param callable(): mixed $action
     */
    private function expectRefusal(string $expected, callable $action, null|string $reason = null): void
    {
        try {
            $action();
        } catch (Throwable $e) {
            $thrown = $e instanceof HandlerFailedException ? ($e->getPrevious() ?? $e) : $e;
            self::assertInstanceOf($expected, $thrown);

            if ($reason !== null) {
                self::assertInstanceOf(OnlineTimelapseRefused::class, $thrown);
                self::assertSame($reason, $thrown->reason);
            }

            return;
        }

        self::fail("{$expected} expected");
    }

    private function insertMedia(string $kind, int $count, int $bytes, int $run, bool $uploaded = true, bool $abandoned = false): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO online_entry_media (id, online_entry_id, kind, taken_ms, store, object_key, content_type, declared_bytes, uploaded_at_ms, verified_bytes, run_started_at_ms, abandoned_at, created_at)
             SELECT gen_uuid_v7(), :onlineEntry, :kind, CAST(:run AS bigint) + n, 'primary', 'online/limits/' || :kind || n || :suffix, 'image/jpeg', :bytes, :uploadedAt, :verified, :runOfChunk, :abandonedAt, " . TestClock::SQL_NOW . "
             FROM generate_series(1, :count) AS n",
            [
                'suffix' => $abandoned ? '-abandoned-' . bin2hex(random_bytes(4)) : '',
                'abandonedAt' => $abandoned ? TestClock::now()->format('Y-m-d H:i:s') : null,
                'onlineEntry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
                'kind' => $kind,
                'run' => $run,
                'bytes' => $bytes,
                'uploadedAt' => $uploaded ? $run + 1_000 : null,
                'verified' => $uploaded ? $bytes : null,
                'runOfChunk' => $kind === 'timelapse_chunk' ? $run : null,
                'count' => $count,
            ],
        );
    }
}
