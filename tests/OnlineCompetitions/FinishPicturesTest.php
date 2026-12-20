<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineEntryAlreadyConfirmed;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Message\RegisterOnlineMedia;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineReviewEntry;
use SpeedPuzzling\Web\Results\OnlineReviewFlag;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReview;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The pictures around a Done (docs/features/online-competitions/venue.md §4): a camera round confirms a finish by itself
 * only when a picture shows it - its own, or a periodic one at most 90 s older. A camera that died leaves neither, with
 * one device as with two; a picture that arrives later settles it. And the pictures of a run whose result was recorded
 * automatically are taken as long as the run goes on ("Keep puzzling").
 */
final class FinishPicturesTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

    private Connection $connection;
    private int $startMs;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->round(OnlineCameraMode::Required, OnlineConfirmation::Automatic);
        $this->startMs = $this->startOnlineRound();
    }

    /**
     * The walk of 2026-12-17: the filming phone was closed 38 s into the round, its last picture at 0:20, Done at 1:53
     */
    public function testACameraThatDiedLeavesTheDoneToAHost(): void
    {
        $this->picture(OnlineMediaKind::Periodic, $this->startMs + 20_000);
        $tapMs = $this->startMs + 113_000;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);

        $this->confirm();
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame('pending', $this->reviewStatus());
        self::assertTrue($this->reviewRow()->waitsForHost);
        $flag = $this->flag();
        self::assertNotNull($flag);
        self::assertSame(20, $flag->seconds, 'when in the round the last picture was taken');
        $entry = $this->stateEntry();
        self::assertTrue($entry['waitsForHost'] ?? null, 'their page never says "recorded"');
        self::assertTrue($entry['waitsForPictures'] ?? null);

        // Without any picture in the run
        $this->connection->executeStatement('DELETE FROM online_entry_media');
        self::assertNotNull($this->flag());
        self::assertNull($this->flag()->seconds);
    }

    /**
     * @return iterable<string, array{OnlineMediaKind, int, bool}>
     */
    public static function pictures(): iterable
    {
        yield 'the photo of the Done' => [OnlineMediaKind::Button, 200, true];
        yield 'the burst of the Done' => [OnlineMediaKind::Burst, 0, true];
        yield 'a picture 90 s before' => [OnlineMediaKind::Periodic, -90_000, true];
        yield 'a picture more than 90 s before' => [OnlineMediaKind::Periodic, -90_001, false];
        yield 'only a picture after the Done' => [OnlineMediaKind::Periodic, 5_000, false];
        yield 'the photo at time-up shows no Done' => [OnlineMediaKind::End, -1_000, false];
    }

    #[DataProvider('pictures')]
    public function testADoneIsConfirmedByItselfOnlyWithAPictureAroundIt(OnlineMediaKind $kind, int $offsetMs, bool $confirmed): void
    {
        $tapMs = $this->startMs + 600_000;
        $tap = $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);
        $this->picture($kind, $tapMs + $offsetMs, in_array($kind, [OnlineMediaKind::Button, OnlineMediaKind::Burst], true) ? $tap : null);

        $this->confirm();

        self::assertSame($confirmed ? 'confirmed' : 'pending', $this->reviewStatus());
        self::assertSame($confirmed, $this->flag() === null);
        self::assertSame($confirmed, isset($this->stateEntry()['waitsForHost']) === false);
    }

    public function testOnlyPicturesFoundInTheStoreCountAndTheSimpleTimerNeedsNone(): void
    {
        $tapMs = $this->startMs + 600_000;
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tap = $this->finishTap($onlineEntry, $tapMs);
        // The phone says it uploaded it - the store was not asked yet (or has nothing)
        $this->evidence($onlineEntry, OnlineMediaKind::Button, $tapMs, $tap);

        $this->confirm();
        self::assertSame('pending', $this->reviewStatus());

        // The organiser's own round: they look at every result anyway, nothing is flagged
        $this->round(OnlineCameraMode::Required, OnlineConfirmation::Review);
        self::assertNull($this->flag());

        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        self::assertNull($this->flag());
        $this->confirm();
        self::assertSame('confirmed', $this->reviewStatus());
    }

    public function testTheFlagWaitsUntilThePicturesHadTheirTime(): void
    {
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), TestClock::milliseconds() - 12_000);

        self::assertNull($this->flag(), 'the photo of a Done 12 s ago is still on its way');
        self::assertArrayNotHasKey('waitsForHost', $this->stateEntry());
        $this->confirm();
        self::assertSame('pending', $this->reviewStatus(), '... and nothing is confirmed before it comes');
    }

    /**
     * @return iterable<string, array{OnlineMediaKind, int, int, bool}>
     */
    public static function arrivals(): iterable
    {
        yield 'the photo of the Done, two minutes late' => [OnlineMediaKind::Button, 0, 120_000, true];
        yield 'a periodic picture from before the Done' => [OnlineMediaKind::Periodic, -30_000, 120_000, true];
        yield 'a picture that shows no Done' => [OnlineMediaKind::Periodic, -200_000, 120_000, false];
        yield 'in time: the Done\'s own confirmation is still to come' => [OnlineMediaKind::Button, 0, 12_000, false];
    }

    #[DataProvider('arrivals')]
    public function testAPictureThatArrivesLaterSettlesIt(OnlineMediaKind $kind, int $offsetMs, int $tapAgoMs, bool $asked): void
    {
        $tapMs = TestClock::milliseconds() - $tapAgoMs;
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tap = $this->finishTap($onlineEntry, $tapMs);
        $media = $this->evidence($onlineEntry, $kind, $tapMs + $offsetMs, $kind === OnlineMediaKind::Button ? $tap : null);
        self::getContainer()->get(FakeOnlineMediaStorage::class)->upload($media);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $this->handle(new VerifyOnlineMedia($media->id->toString()));

        $queued = array_values(array_filter($transport->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof AutoConfirmOnlineFinish));
        self::assertCount($asked ? 1 : 0, $queued);

        if ($asked) {
            $message = $queued[0]->getMessage();
            assert($message instanceof AutoConfirmOnlineFinish);
            $this->handle($message);
            self::assertSame('confirmed', $this->reviewStatus());

            // Delivered again, or the next picture: confirmed already, nobody is asked
            $transport->reset();
            $next = $this->evidence($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineMediaKind::Periodic, $tapMs - 1_000);
            self::getContainer()->get(FakeOnlineMediaStorage::class)->upload($next);
            $this->handle(new VerifyOnlineMedia($next->id->toString()));
            self::assertSame([], $transport->getSent());
        }
    }

    public function testAfterKeepPuzzlingTheRunsPicturesAreTakenAndTheNextDoneCounts(): void
    {
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $firstMs = $this->startMs + 600_000;
        $first = $this->finishTap($onlineEntry, $firstMs);
        $this->picture(OnlineMediaKind::Button, $firstMs, $first);
        $this->confirm();
        self::assertSame('confirmed', $this->reviewStatus());

        $this->phoneEvent($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineEventType::FinishButtonContinued, $firstMs + 40_000, ['eventId' => $first]);
        // The pictures go on being taken - and the photo of the next Done may be asked for before the Done is stored
        $this->register(OnlineMediaKind::Periodic, $firstMs + 60_000);
        $this->register(OnlineMediaKind::Button, $firstMs + 100_000, Uuid::uuid7()->toString());

        // The second Done without any picture waits - and the first result is gone (KeepPuzzlingAfterAutomaticResultTest)
        $secondMs = $this->startMs + 900_000;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $secondMs);
        $this->confirm();
        self::assertNull($this->officialSeconds());
        self::assertTrue($this->reviewRow()->waitsForHost);

        $this->picture(OnlineMediaKind::Periodic, $secondMs - 20_000);
        $this->confirm();
        self::assertSame(900, $this->officialSeconds());
        self::assertNull($this->flag());

        // Of another run (before its start) or long after the end: closed
        $this->assertRefused($this->startMs - 5_000);
        $this->endOnlineRound(800);
        $this->entityManager()->clear();
        $this->assertRefused($secondMs + 30_000);
    }

    /**
     * A result a host confirmed closes the evidence - removed again, the puzzler may go on and finish again: the host needs
     * the pictures of that finish
     */
    public function testARemovedResultOfAHostOpensTheEvidenceAgain(): void
    {
        $this->round(OnlineCameraMode::Required, OnlineConfirmation::Review);
        $firstMs = $this->startMs + 600_000;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $firstMs);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmOnlineResult(
            self::COMPETITION,
            self::ROUND,
            self::OLIVIA,
            $firstMs,
            OnlineConfirmedSource::Button,
            null,
            PlayerFixture::PLAYER_ADMIN,
            RoundEntryResult::none(),
        ));
        $this->entityManager()->clear();
        $this->assertRefused($firstMs + 60_000);

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant_round SET result_seconds = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->entityManager()->clear();
        $this->register(OnlineMediaKind::Periodic, $firstMs + 60_000);
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM online_entry_media WHERE taken_ms = :taken', ['taken' => $firstMs + 60_000]));
        $this->assertRefused($this->startMs - 5_000);
    }

    private function round(OnlineCameraMode $cameraMode, OnlineConfirmation $confirmation): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode($cameraMode, $confirmation);
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    private function picture(OnlineMediaKind $kind, int $takenMs, null|string $eventId = null): void
    {
        $this->evidence($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $kind, $takenMs, $eventId, verified: true);
        $this->entityManager()->clear();
    }

    private function confirm(): void
    {
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
    }

    private function handle(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message, [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    private function register(OnlineMediaKind $kind, int $takenMs, null|string $eventId = null): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterOnlineMedia(
            mediaId: Uuid::uuid7()->toString(),
            participantId: self::OLIVIA,
            roundId: self::ROUND,
            deviceId: OnlineRoundsFixture::DEVICE_CONNECTED,
            kind: $kind,
            takenMs: $takenMs,
            bytes: 1_000,
            contentType: 'image/jpeg',
            relatedEventId: $eventId,
        ));
        $this->entityManager()->clear();
    }

    private function assertRefused(int $takenMs): void
    {
        try {
            $this->register(OnlineMediaKind::Periodic, $takenMs);
            self::fail('refused');
        } catch (OnlineEntryAlreadyConfirmed) {
            $this->entityManager()->clear();
        }
    }

    private function reviewRow(): OnlineReviewEntry
    {
        $this->entityManager()->clear();
        $row = self::getContainer()->get(OnlineReview::class)->row($this->onlineRound(), self::OLIVIA);
        self::assertNotNull($row);

        return $row;
    }

    private function flag(): null|OnlineReviewFlag
    {
        return array_find($this->reviewRow()->flags, static fn (OnlineReviewFlag $flag): bool => $flag->code === OnlineReviewFlag::NO_FINISH_PICTURES);
    }

    /**
     * @return array<string, mixed>
     */
    private function stateEntry(): array
    {
        $this->entityManager()->clear();
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        $entry = self::getContainer()->get(OnlineRoundState::class)->forParticipant($access)['entry'];
        self::assertNotNull($entry);

        return $entry;
    }

    private function reviewStatus(): mixed
    {
        return $this->connection->fetchOne('SELECT review_status FROM online_entry WHERE entry_id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
    }

    private function officialSeconds(): mixed
    {
        return $this->connection->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
    }
}
