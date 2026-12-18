<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\ChangeOnlineTimelapseConsent;
use SpeedPuzzling\Web\Message\DeleteOnlineMediaOfParticipant;
use SpeedPuzzling\Web\Message\ForgetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapseRender;
use SpeedPuzzling\Web\Message\PruneOnlineMedia;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapsesOfRound;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RenderOnlineTimelapse;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\MessageHandler\PlanOnlineTimelapseRenderHandler;
use SpeedPuzzling\Web\MessageHandler\PlanOnlineTimelapsesOfRoundHandler;
use SpeedPuzzling\Web\MessageHandler\PruneOnlineMediaHandler;
use SpeedPuzzling\Web\MessageHandler\RenderOnlineTimelapseHandler;
use SpeedPuzzling\Web\MessageHandler\VerifyOnlineMediaHandler;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeOnlineTimelapseFfmpeg;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The time-lapse worker (venue.md §5 "As built: G, pull request 2"): one video per entry and run from the run's chunks in
 * the own bucket, made once whatever asks twice, a failure recorded and tried once more at most, a dead worker's claim
 * taken again, nothing kept when the consent goes meanwhile; when it is made (Done + 3 min, the last chunk after the undo
 * window, the round's end + 3 min); kept 30 days. ffmpeg is FakeOnlineTimelapseFfmpeg (the real encode:
 * OnlineTimelapseFfmpegSmokeTest).
 */
final class OnlineTimelapseRenderTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private EntityManagerInterface $entityManager;
    private MessageBusInterface $bus;
    private FakeOnlineTimelapseFfmpeg $ffmpeg;
    private FakeOnlineMediaStorage $storage;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $ffmpeg = self::getContainer()->get(FakeOnlineTimelapseFfmpeg::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(FakeOnlineTimelapseFfmpeg::class, $ffmpeg);
        $this->ffmpeg = $ffmpeg;
        $this->ffmpeg->reset();
        $this->storage = self::getContainer()->get(FakeOnlineMediaStorage::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testTheRunsChunksMakeOneVideoWhateverAsksTwiceAndItsOwnerIsTold(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $this->chunk($run, $run + 61_500, 5);

        $this->render($run);
        $this->render($run);

        self::assertCount(1, $this->ffmpeg->runs, 'rendered once');
        self::assertSame(25, $this->ffmpeg->runs[0]['frames']);
        // The round's clock on every picture: the first at 0:01, the last at 1:13 (+ 61.5 s + 4 × 3 s)
        self::assertStringContainsString(',Clock,,0,0,0,,0:01', $this->ffmpeg->runs[0]['subtitles']);
        self::assertStringContainsString(',Clock,,0,0,0,,1:13', $this->ffmpeg->runs[0]['subtitles']);

        $video = $this->database()->fetchAssociative('SELECT * FROM online_timelapse_video WHERE online_entry_id = :entry', ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        self::assertIsArray($video);
        self::assertSame('ready', $video['status']);
        self::assertSame(25, $video['frames']);
        self::assertNull($video['shared_at'], 'others watch only once the owner allows it');
        $media = $this->database()->fetchAssociative('SELECT * FROM online_entry_media WHERE id = :id', ['id' => $video['media_id']]);
        self::assertIsArray($media);
        self::assertSame('timelapse_video', $media['kind']);
        self::assertSame(OnlineMediaStore::Dedicated->value, $media['store']);
        self::assertIsString($video['id']);
        self::assertIsString($video['claim_token']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $video['claim_token']);
        self::assertSame(sprintf('online/%s/%s/%s/%s-%s.mp4', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $video['id'], $video['claim_token']), $media['object_key']);
        self::assertSame(strlen(FakeOnlineTimelapseFfmpeg::VIDEO), $media['verified_bytes']);
        self::assertSame(FakeOnlineTimelapseFfmpeg::VIDEO, $this->storage->contentOf(OnlineMediaStore::Dedicated, $media['object_key']));

        // "Your time-lapse is ready" - once, for the signed-in owner of the proven link (bell; its push follows NotificationCreated)
        self::assertSame(1, $this->database()->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE type = 'OnlineTimelapseReady' AND player_id = :player AND target_competition_round_id = :round",
            ['player' => PlayerFixture::PLAYER_REGULAR, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        ));
        // The review never sees it, nor does the evidence's quota count it
        self::assertSame(0, $this->database()->fetchOne("SELECT COUNT(*) FROM online_entry_media WHERE kind = 'timelapse_video' AND online_entry_id <> :entry", ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]));
    }

    public function testAFailureIsRecordedAndTriedOnceMoreAtMost(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $this->ffmpeg->failWith('ffmpeg');

        $this->render($run);
        self::assertSame(['failed', 'ffmpeg', 1], $this->videoState($run));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM online_entry_media WHERE kind = 'timelapse_video'"));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM notification WHERE type = 'OnlineTimelapseReady'"));

        // A later trigger takes it once more, then never again - no retry loop
        $this->render($run);
        $this->render($run);
        self::assertCount(2, $this->ffmpeg->runs);
        self::assertSame(['failed', 'ffmpeg', 2], $this->videoState($run));
    }

    public function testAClaimOfAWorkerThatDiedIsTakenAgainOnceItIsStale(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $videoId = Uuid::uuid7()->toString();
        $this->database()->executeStatement(
            "INSERT INTO online_timelapse_video (id, online_entry_id, run_started_at_ms, status, attempts, claimed_at, claim_token) VALUES (:id, :entry, :run, 'rendering', 1, " . TestClock::SQL_NOW . " - INTERVAL '5 minutes', 'deadworker000000')",
            ['id' => $videoId, 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run],
        );

        // Being made by another worker right now
        $this->render($run);
        self::assertCount(0, $this->ffmpeg->runs);

        $this->database()->executeStatement("UPDATE online_timelapse_video SET claimed_at = " . TestClock::SQL_NOW . " - INTERVAL '61 minutes' WHERE id = :id", ['id' => $videoId]);
        $this->render($run);
        self::assertCount(1, $this->ffmpeg->runs);
        self::assertSame(['ready', null, 2], $this->videoState($run));
        self::assertSame($videoId, $this->database()->fetchOne('SELECT media_id FROM online_timelapse_video WHERE id = :id', ['id' => $videoId]), 'the same id');
    }

    /**
     * Two attempts at once (venue.md §5 "Two attempts at once"): the first went stale while still alive - its ffmpeg ran
     * past the threshold - and the video was taken again and made. Each attempt has its own claim token, so its own work
     * directory and object: the stale one still finishes its encode (nothing wiped its directory) and is then refused -
     * its upload deleted, the ready video and its object untouched, one notice.
     */
    public function testAStaleAttemptFinishingAfterARetakeChangesNothing(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $this->ffmpeg->meanwhile = function () use ($run): void {
            $this->ffmpeg->meanwhile = null;
            $this->database()->executeStatement('UPDATE online_timelapse_video SET claimed_at = ' . TestClock::SQL_NOW . " - INTERVAL '61 minutes'");
            // Another worker takes the stale claim and makes the video, while the first one's ffmpeg still runs
            $this->render($run);
        };

        $this->render($run);

        self::assertCount(2, $this->ffmpeg->runs);
        self::assertSame(['ready', null, 2], $this->videoState($run));
        $key = $this->database()->fetchOne("SELECT object_key FROM online_entry_media WHERE kind = 'timelapse_video'");
        self::assertIsString($key);
        self::assertSame(FakeOnlineTimelapseFfmpeg::VIDEO, $this->storage->contentOf(OnlineMediaStore::Dedicated, $key), 'the ready video\'s object stays');
        $deleted = array_values(array_filter($this->storage->deleted(), static fn (string $address): bool => str_ends_with($address, '.mp4')));
        self::assertCount(1, $deleted, 'the stale attempt made its video in its own directory, and its upload is deleted');
        self::assertNotSame('dedicated/' . $key, $deleted[0]);
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM notification WHERE type = 'OnlineTimelapseReady'"));
    }

    /**
     * A claim no redelivery took again (the worker died, so did the message): the daily prune asks for it once more
     * while attempts are left, then fails it as `stuck` - no video says "being made" for ever. A fresh claim is left alone.
     */
    public function testAStuckVideoIsAskedForAgainByThePruneThenFailsAsStuck(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $this->database()->executeStatement(
            "INSERT INTO online_timelapse_video (id, online_entry_id, run_started_at_ms, status, attempts, claimed_at, claim_token) VALUES (:id, :entry, :run, 'rendering', 1, " . TestClock::SQL_NOW . " - INTERVAL '59 minutes', 'deadworker000000')",
            ['id' => Uuid::uuid7()->toString(), 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run],
        );

        $this->bus->dispatch(new PruneOnlineMedia(30));
        $early = $this->sent('timelapse', RenderOnlineTimelapse::class);
        self::assertCount(0, $early, 'still within its time');

        $this->database()->executeStatement('UPDATE online_timelapse_video SET claimed_at = ' . TestClock::SQL_NOW . " - INTERVAL '61 minutes'");
        $this->bus->dispatch(new PruneOnlineMedia(30));
        $asked = $this->sent('timelapse', RenderOnlineTimelapse::class);
        self::assertCount(1, $asked);
        self::assertInstanceOf(RenderOnlineTimelapse::class, $asked[0]->getMessage());
        self::assertSame($run, $asked[0]->getMessage()->runStartedAtMs);
        self::assertSame(['rendering', null, 1], $this->videoState($run), 'its claim counts the attempt when the worker takes it');

        // That attempt died too: no attempt left
        $this->database()->executeStatement('UPDATE online_timelapse_video SET attempts = 2');
        // A new cron run reads the row afresh (this kernel's entity manager still holds the earlier one)
        $this->entityManager->clear();
        $this->transport('timelapse')->reset();
        $this->bus->dispatch(new PruneOnlineMedia(30));
        $noAttemptLeft = $this->sent('timelapse', RenderOnlineTimelapse::class);
        self::assertCount(0, $noAttemptLeft);
        self::assertSame(['failed', 'stuck', 2], $this->videoState($run));
    }

    /**
     * More pictures than the worker takes (OnlineTimelapseComposer::MAX_FRAMES_BYTES) fail the same way every time - it is
     * never taken again
     */
    public function testATooLargeVideoIsNeverTakenAgain(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $this->database()->executeStatement(
            "INSERT INTO online_timelapse_video (id, online_entry_id, run_started_at_ms, status, attempts, claimed_at, claim_token, failure) VALUES (:id, :entry, :run, 'failed', 1, " . TestClock::SQL_NOW . " - INTERVAL '5 minutes', 'firstattempt0000', 'too_large')",
            ['id' => Uuid::uuid7()->toString(), 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run],
        );

        $this->render($run);

        self::assertCount(0, $this->ffmpeg->runs);
        self::assertSame(['failed', 'too_large', 1], $this->videoState($run));
    }

    public function testAWithdrawalWhileTheVideoIsMadeKeepsNothingOfIt(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        // What a withdrawal does first (DeleteOnlineMediaOfParticipantHandler), from another process, while ffmpeg runs
        $this->ffmpeg->meanwhile = function (): void {
            $this->bus->dispatch(new ForgetOnlineTimelapseVideos(OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        };

        $this->render($run);

        self::assertCount(1, $this->ffmpeg->runs);
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM online_timelapse_video'));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM online_entry_media WHERE kind = 'timelapse_video'"));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM notification WHERE type = 'OnlineTimelapseReady'"));
        self::assertCount(1, array_filter($this->storage->deleted(), static fn (string $address): bool => str_ends_with($address, '.mp4')), 'the uploaded MP4 is deleted');
    }

    public function testNothingIsMadeWithoutTheConsentOrWithoutAPicture(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->render($run);
        $this->switchOn();
        $this->render($run);

        self::assertCount(0, $this->ffmpeg->runs);
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM online_timelapse_video'));
    }

    public function testDoneAsksThreeMinutesLaterAndThePlannerWaitsForTheRunToBeOver(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);

        // Running, no Done yet: not due
        $this->plan($run);
        self::assertSame([], $this->sent('timelapse', RenderOnlineTimelapse::class));

        $this->event($run, 'finish.button', $run + 300_000);
        $planned = $this->sent('async', PlanOnlineTimelapseRender::class);
        self::assertCount(1, $planned);
        self::assertSame(PlanOnlineTimelapseRenderHandler::AFTER_DONE_MS, $planned[0]->last(DelayStamp::class)?->getDelay());

        $this->plan($run);
        self::assertCount(1, $this->sent('timelapse', RenderOnlineTimelapse::class));

        // "Keep puzzling" after Done: not over - the next Done asks again
        $this->transport('timelapse')->reset();
        $this->event($run, 'finish.button.continued', $run + 310_000);
        $this->plan($run);
        self::assertSame([], $this->sent('timelapse', RenderOnlineTimelapse::class));
    }

    public function testTheLastShortChunkAsksOnceDonesUndoWindowIsOverAndWaitsForChunksOnTheirWay(): void
    {
        $run = $this->startRound(minutesAgo: 10);
        $this->switchOn();
        $last = $this->chunk($run, $run + 61_500, 5, verified: false);

        self::getContainer()->get(VerifyOnlineMediaHandler::class)(new VerifyOnlineMedia($last));
        $this->entityManager->flush();
        $planned = $this->sent('async', PlanOnlineTimelapseRender::class);
        self::assertCount(1, $planned);
        $message = $planned[0]->getMessage();
        self::assertInstanceOf(PlanOnlineTimelapseRender::class, $message);
        self::assertTrue($message->lastChunk);
        self::assertSame(OnlineAutoConfirmTiming::DELAY_MS, $planned[0]->last(DelayStamp::class)?->getDelay());

        // A full chunk still on its way: the last one does not decide, the 3 minutes after Done will
        $this->event($run, 'finish.button', $run + 70_000);
        $this->chunk($run, $run + 1_500, 20, verified: false);
        $this->plan($run, lastChunk: true);
        self::assertSame([], $this->sent('timelapse', RenderOnlineTimelapse::class));
        $this->plan($run);
        self::assertCount(1, $this->sent('timelapse', RenderOnlineTimelapse::class));
    }

    public function testTheRoundsEndAsksForTheVideosOfEverybodyWithoutOne(): void
    {
        $run = $this->startRound(minutesAgo: 70);
        $this->switchOn();
        $this->chunk($run, $run + 1_500, 20);
        $onlineRound = $this->entityManager->find(OnlineRound::class, OnlineRoundsFixture::ONLINE_ROUND_SOLO);
        self::assertNotNull($onlineRound);

        self::getContainer()->get(OnlineRoundEndSafetyNet::class)->plan($onlineRound, TestClock::now());
        $asked = $this->sent('async', PlanOnlineTimelapsesOfRound::class);
        self::assertCount(1, $asked);
        self::assertSame(PlanOnlineTimelapseRenderHandler::AFTER_DONE_MS, $asked[0]->last(DelayStamp::class)?->getDelay(), 'the end was 10 minutes ago: 3 minutes from now');

        $this->transport('async')->reset();
        self::getContainer()->get(PlanOnlineTimelapsesOfRoundHandler::class)(new PlanOnlineTimelapsesOfRound(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $run));
        self::assertCount(1, $this->sent('async', PlanOnlineTimelapseRender::class));

        // Nobody has a Done, the round ended: due
        $this->plan($run);
        self::assertCount(1, $this->sent('timelapse', RenderOnlineTimelapse::class));
    }

    public function testTheVideoIsKeptThirtyDaysAndGoesWithTheTimelapseSwitch(): void
    {
        $kept = OnlineTimelapseScene::seed(self::getContainer(), daysAgo: 29);
        $old = OnlineTimelapseScene::seed(self::getContainer(), daysAgo: 31);

        self::getContainer()->get(PruneOnlineMediaHandler::class)(new PruneOnlineMedia(30));
        self::assertSame(1, $this->rowsOf('SELECT COUNT(*) FROM online_timelapse_video'));
        self::assertSame($kept, $this->database()->fetchOne('SELECT id FROM online_timelapse_video'));
        self::assertNotContains($old, [$kept]);

        // "Make my time-lapse" off = its pictures and its video go (also on a withdrawal or an account deletion)
        $this->bus->dispatch(new DeleteOnlineMediaOfParticipant(OnlineRoundsFixture::PARTICIPANT_CONNECTED, timelapseOnly: true));
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM online_timelapse_video'));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM online_entry_media WHERE kind = 'timelapse_video'"));
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM online_entry_media WHERE kind <> 'timelapse_video'"), 'the evidence stays');
        self::assertContains('dedicated/' . sprintf('online/%s/%s/%s/%s-%s.mp4', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $kept, OnlineTimelapseScene::CLAIM_TOKEN), $this->storage->deleted());
    }

    private function startRound(int $minutesAgo): int
    {
        $round = $this->entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);
        $round->resetStopwatch();
        $round->startStopwatch(TestClock::now()->modify(sprintf('-%d minutes', $minutesAgo)), onlineTiming: true);
        $this->entityManager->flush();
        self::assertNotNull($round->stopwatchStartedAt);

        return $round->stopwatchStartedAt->getTimestamp() * 1000;
    }

    private function switchOn(): void
    {
        $this->bus->dispatch(new ChangeOnlineTimelapseConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED, true));
    }

    /**
     * A chunk of the run in the own bucket: `frames` tiny JPEGs back to back, one every 3 s from `firstCaptureMs`
     *
     * @return string its media id
     */
    private function chunk(int $run, int $firstCaptureMs, int $frames, bool $verified = true): string
    {
        $mediaId = Uuid::uuid7()->toString();
        $key = sprintf('online/%s/%s/%s/%s.mjpeg', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $mediaId);
        $bytes = '';
        $manifest = [];

        for ($frame = 0; $frame < $frames; $frame++) {
            $jpeg = self::jpeg();
            $manifest[] = ['offset' => strlen($bytes), 'length' => strlen($jpeg), 'captureMs' => $firstCaptureMs + $frame * 3_000];
            $bytes .= $jpeg;
        }

        $this->database()->executeStatement(
            "INSERT INTO online_entry_media (id, online_entry_id, kind, taken_ms, store, object_key, content_type, declared_bytes, created_at, run_started_at_ms, uploaded_at_ms, verified_bytes, manifest)
             VALUES (:id, :entry, 'timelapse_chunk', :taken, 'dedicated', :key, 'application/octet-stream', :bytes, " . TestClock::SQL_NOW . ', :run, :taken, :verified, :manifest)',
            ['id' => $mediaId, 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'taken' => $firstCaptureMs, 'key' => $key, 'bytes' => strlen($bytes), 'run' => $run, 'verified' => $verified ? strlen($bytes) : null, 'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR)],
        );
        $this->storage->putContent(OnlineMediaStore::Dedicated, $key, $bytes, 'application/octet-stream');

        return $mediaId;
    }

    private static function jpeg(): string
    {
        static $jpeg = null;

        if ($jpeg === null) {
            $image = imagecreatetruecolor(64, 36);
            self::assertNotFalse($image);
            ob_start();
            imagejpeg($image, null, 70);
            $jpeg = (string) ob_get_clean();
        }

        return $jpeg;
    }

    private function event(int $run, string $type, int $clientMs): void
    {
        $this->bus->dispatch(new RecordOnlineEntryEvents(
            participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            deviceId: OnlineRoundsFixture::DEVICE_CONNECTED,
            events: [['id' => Uuid::uuid7()->toString(), 'type' => $type, 'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'clientMs' => $clientMs, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => []]],
        ));
        self::assertGreaterThan($run, $clientMs);
    }

    private function render(int $run): void
    {
        self::getContainer()->get(RenderOnlineTimelapseHandler::class)(new RenderOnlineTimelapse(OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, $run));
    }

    private function plan(int $run, bool $lastChunk = false): void
    {
        self::getContainer()->get(PlanOnlineTimelapseRenderHandler::class)(new PlanOnlineTimelapseRender(OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, $run, $lastChunk));
    }

    /**
     * @return array{0: string, 1: null|string, 2: int}
     */
    private function videoState(int $run): array
    {
        $row = $this->database()->fetchAssociative(
            'SELECT status, failure, attempts FROM online_timelapse_video WHERE online_entry_id = :entry AND run_started_at_ms = :run',
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run],
        );
        self::assertIsArray($row);
        self::assertIsString($row['status']);
        self::assertIsInt($row['attempts']);

        return [$row['status'], is_string($row['failure']) ? $row['failure'] : null, $row['attempts']];
    }

    /**
     * @param class-string $class
     * @return list<Envelope>
     */
    private function sent(string $transport, string $class): array
    {
        return array_values(array_filter(
            $this->transport($transport)->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof $class,
        ));
    }

    private function transport(string $name): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.' . $name);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function rowsOf(string $sql): int
    {
        $count = $this->database()->fetchOne($sql);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
