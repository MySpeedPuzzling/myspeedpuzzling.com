<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineEntryAlreadyConfirmed;
use SpeedPuzzling\Web\Exceptions\OnlinePairingCodeNotUsable;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\CreateOnlinePairingCode;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RedeemOnlinePairingCode;
use SpeedPuzzling\Web\Message\RegisterOnlineMedia;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlinePairingCodeIssued;
use SpeedPuzzling\Web\Results\RecordedOnlineEntryEvents;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryLiveSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlinePairingCodeText;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Two devices of one entry (docs/features/online-competitions/venue.md §4): what the server does with their roles, their
 * taps, their evidence and their pairing code. The finish rule itself is pinned by OnlineFinishRuleTest.
 *
 * @phpstan-import-type OnlineState from OnlineRoundState
 */
final class TwoDevicesTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    // The fixture's device holds the entry - the camera phone
    private const string CAMERA = OnlineRoundsFixture::DEVICE_CONNECTED;
    private const string NOTEBOOK = 'notebook-device-1';

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testADoneButtonDeviceNeverTakesTheEntryAndTheCameraDeviceKeepsIt(): void
    {
        $nowMs = TestClock::milliseconds();
        $camera = $this->record(self::CAMERA, [self::ready($nowMs - 5_000, camera: true, controls: false, sound: false)]);
        $notebook = $this->record(self::NOTEBOOK, [self::ready($nowMs, camera: false, controls: true, sound: true)]);

        self::assertFalse($camera->activeDeviceChanged);
        self::assertFalse($notebook->activeDeviceChanged, 'a paired Done button is no takeover');
        self::assertSame([OnlineRoundsFixture::ENTRY_CONNECTED], $notebook->signalEntries, 'the camera phone hears of its partner');
        self::assertSame(self::CAMERA, $this->activeDevice());
        self::assertSame([
            [self::NOTEBOOK, false, true, true],
            [self::CAMERA, true, false, false],
        ], $this->devices());
    }

    public function testTheOtherDeviceTakesTheCameraAndTheSoundGoesToOneDeviceOnly(): void
    {
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($nowMs - 10_000, camera: true, controls: false, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($nowMs - 8_000, camera: false, controls: true, sound: true)]);

        // The camera phone died: the notebook films now
        $taken = $this->record(self::NOTEBOOK, [self::ready($nowMs - 6_000, camera: true, controls: true, sound: true)]);
        self::assertTrue($taken->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // The phone is back and takes the sound
        $this->record(self::CAMERA, [self::ready($nowMs - 4_000, camera: false, controls: true, sound: true)]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());
        self::assertSame([
            [self::NOTEBOOK, true, true, false],
            [self::CAMERA, false, true, true],
        ], $this->devices());

        // A declaration from before, arriving late, changes nothing
        $this->record(self::NOTEBOOK, [self::ready($nowMs - 9_000, camera: false, controls: true, sound: true)]);
        self::assertSame([
            [self::NOTEBOOK, true, true, false],
            [self::CAMERA, false, true, true],
        ], $this->devices());
    }

    public function testADeviceAloneHasNoRowAndNoSignal(): void
    {
        $recorded = $this->record(self::CAMERA, [self::ready(TestClock::milliseconds(), camera: true, controls: true, sound: true, paired: false)]);

        self::assertSame([], $recorded->signalEntries);
        self::assertSame([], $this->devices());
    }

    public function testEveryDeviceReadsTheFinishOfTheOtherAndTheEntrysSignalTopic(): void
    {
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: false, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $tap = self::event('finish.button', $nowMs - 30_000);
        $this->record(self::NOTEBOOK, [$tap]);

        $state = $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED);
        $entry = $state['entry'];
        self::assertIsArray($entry);
        self::assertSame(['eventId' => $tap['id'], 'momentMs' => $nowMs - 30_000, 'deviceId' => self::NOTEBOOK, 'lastMomentMs' => $nowMs - 30_000], $entry['finish']);
        self::assertCount(1, $entry['runTaps']);
        self::assertCount(2, $entry['devices']);
        self::assertContains(OnlineEntryLiveSignal::topic(OnlineRoundsFixture::ENTRY_CONNECTED), $state['mercure']['topics'] ?? []);

        // The camera phone takes it back ("I tapped by mistake" works on both)
        $this->record(self::CAMERA, [self::event('finish.button.undone', $nowMs - 25_000, ['eventId' => $tap['id']])]);
        $entry = $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry'];
        self::assertIsArray($entry);
        self::assertNull($entry['finish']);
    }

    public function testTapsOfBothDevicesAreOneFinishAtTheEarliestAndAnUndoOnOneTakesBackBoth(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $phoneTap = self::event('finish.button', $nowMs - 63_000);
        $notebookTap = self::event('finish.button', $nowMs - 60_000);
        $this->record(self::NOTEBOOK, [$notebookTap]);
        $this->record(self::CAMERA, [$phoneTap]);
        $this->record(self::NOTEBOOK, [self::event('finish.button.undone', $nowMs - 55_000, ['eventId' => $notebookTap['id']])]);

        $this->autoConfirm();

        self::assertSame('pending', $this->reviewStatus(), 'an undo on one device took back the taps of both');
    }

    public function testTapsOfBothDevicesAreConfirmedAtTheEarliestOnceTheLastUndoWindowPassed(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $this->record(self::CAMERA, [self::event('finish.button', $nowMs - 17_000)]);
        $this->record(self::NOTEBOOK, [self::event('finish.button', $nowMs - 9_000)]);

        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus(), 'the notebook\'s tap may still be taken back');

        $this->connection->executeStatement('UPDATE online_entry_event SET client_ms = client_ms - 5000 WHERE online_entry_id = :id AND type = :type', [
            'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
            'type' => 'finish.button',
        ]);
        $this->autoConfirm();

        self::assertSame('confirmed', $this->reviewStatus());
        self::assertSame($nowMs - 22_000, $this->connection->fetchOne('SELECT confirmed_moment_ms FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]));
    }

    public function testKeepPuzzlingOnOneDeviceTakesBackTheTapsOfBothAfterTheEnd(): void
    {
        $startMs = $this->startOnlineRound(3000);
        $this->endOnlineRound(60);
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $phoneTap = self::event('finish.button', $nowMs - 600_000);
        $this->record(self::CAMERA, [$phoneTap]);
        $this->record(self::NOTEBOOK, [self::event('finish.button', $nowMs - 597_000)]);
        $this->record(self::NOTEBOOK, [self::event('finish.button.continued', $nowMs - 580_000, ['eventId' => $phoneTap['id']])]);
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        $state = self::getContainer()->get(OnlineRoundState::class)->forParticipant($access);

        self::assertNotNull($state['entry']);
        self::assertNull($state['entry']['finish'], 'Keep puzzling on the notebook took back the phone\'s tap too');
    }

    public function testTheCameraPhonesFinishEvidenceIsTakenForTenMinutesAfterTheResultWasConfirmed(): void
    {
        $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $tap = self::event('finish.button', $nowMs - 60_000);
        $this->record(self::NOTEBOOK, [$tap]);
        $onlineEntry = self::getContainer()->get(OnlineEntryRepository::class)->get(OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED);
        $onlineEntry->confirmAutomatically($nowMs - 60_000, OnlineConfirmedSource::Button, TestClock::now()->modify('-9 minutes'));
        $this->entityManager()->flush();

        $this->registerMedia(OnlineMediaKind::Button, $tap['id']);
        $this->registerMedia(OnlineMediaKind::Burst, $tap['id']);

        foreach ([[OnlineMediaKind::Periodic, null], [OnlineMediaKind::Button, null], [OnlineMediaKind::Button, Uuid::uuid7()->toString()]] as [$kind, $eventId]) {
            try {
                $this->registerMedia($kind, $eventId);
                self::fail('refused: ' . $kind->value);
            } catch (OnlineEntryAlreadyConfirmed) {
                // Refused, as before two devices
            }
        }

        $onlineEntry = self::getContainer()->get(OnlineEntryRepository::class)->get(OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED);
        $onlineEntry->reviewedAt = TestClock::now()->modify('-11 minutes');
        $this->entityManager()->flush();

        $this->expectException(OnlineEntryAlreadyConfirmed::class);
        $this->registerMedia(OnlineMediaKind::Button, $tap['id']);
    }

    public function testAPairingCodeOpensThePersonalLinkOnceWithinTenMinutes(): void
    {
        $code = $this->pairingCode(self::OLIVIA);

        self::assertMatchesRegularExpression('/^[' . OnlinePairingCodeText::ALPHABET . ']{6}$/', $code);
        self::assertFalse((bool) $this->connection->fetchOne('SELECT 1 FROM online_pairing_code WHERE code_hash = :code', ['code' => $code]), 'only its hash is stored');

        // Typed in small letters with a space
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->redeem(strtolower(substr($code, 0, 3)) . ' ' . substr($code, 3)));
        $this->assertNotUsable($code, 'used');

        $expired = $this->pairingCode(self::OLIVIA);
        $this->connection->executeStatement('UPDATE online_pairing_code SET expires_at = :past WHERE code_hash = :hash', [
            'past' => TestClock::now()->modify('-1 second')->format('Y-m-d H:i:s'),
            'hash' => OnlinePairingCodeText::hash($expired),
        ]);
        $this->assertNotUsable($expired, 'expired');

        $renewed = $this->pairingCode(self::OLIVIA);
        $participant = self::getContainer()->get(CompetitionParticipantRepository::class)->get(self::OLIVIA);
        $participant->onlineToken = 'NewTokenAfterRegenerat';
        $this->entityManager()->flush();
        $this->assertNotUsable($renewed, 'a link made anew');
        $this->assertNotUsable('ABCDE', 'not a code');
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function record(string $deviceId, array $events): RecordedOnlineEntryEvents
    {
        $recorded = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordOnlineEntryEvents(
            participantId: self::OLIVIA,
            roundId: self::ROUND,
            deviceId: $deviceId,
            events: $events,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RecordedOnlineEntryEvents::class, $recorded);
        $this->entityManager()->clear();

        return $recorded;
    }

    /**
     * @return array<string, mixed>
     */
    private static function ready(int $clientMs, bool $camera, bool $controls, bool $sound, bool $paired = true): array
    {
        return self::event('device.ready', $clientMs, ['paired' => $paired, 'roles' => ['camera' => $camera, 'controls' => $controls, 'sound' => $sound]]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{id: string, type: string, roundId: string, clientMs: int, offsetMs: float, rttMs: int, data: array<string, mixed>}
     */
    private static function event(string $type, int $clientMs, array $data = []): array
    {
        return ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'roundId' => self::ROUND, 'clientMs' => $clientMs, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => $data];
    }

    private function activeDevice(): mixed
    {
        return $this->connection->fetchOne('SELECT active_device_id FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
    }

    /**
     * @return list<array{string, bool, bool, bool}>
     */
    private function devices(): array
    {
        /** @var list<array{device_id: string, has_camera: bool, has_controls: bool, has_sound: bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT device_id, has_camera, has_controls, has_sound FROM online_entry_device WHERE online_entry_id = :id ORDER BY device_id DESC',
            ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        );

        return array_map(static fn (array $row): array => [$row['device_id'], $row['has_camera'], $row['has_controls'], $row['has_sound']], $rows);
    }

    /**
     * @return OnlineState
     */
    private function stateOf(string $token): array
    {
        $access = self::getContainer()->get(OnlineAccess::class)->forToken($token);

        return self::getContainer()->get(OnlineRoundState::class)->forParticipant($access);
    }

    private function confirmation(OnlineConfirmation $confirmation): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode($onlineRound->cameraMode === OnlineCameraMode::None ? OnlineCameraMode::None : OnlineCameraMode::Required, $confirmation);
        $this->entityManager()->flush();
    }

    private function autoConfirm(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA), [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    private function reviewStatus(): mixed
    {
        return $this->connection->fetchOne('SELECT review_status FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
    }

    private function registerMedia(OnlineMediaKind $kind, null|string $eventId): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterOnlineMedia(
            mediaId: Uuid::uuid7()->toString(),
            participantId: self::OLIVIA,
            roundId: self::ROUND,
            deviceId: self::CAMERA,
            kind: $kind,
            takenMs: TestClock::milliseconds() - 60_000,
            bytes: 1_000,
            contentType: $kind === OnlineMediaKind::Burst ? 'application/octet-stream' : 'image/jpeg',
            relatedEventId: $eventId,
        ));
    }

    private function pairingCode(string $participantId): string
    {
        $issued = self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateOnlinePairingCode($participantId))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(OnlinePairingCodeIssued::class, $issued);
        self::assertEquals(TestClock::now()->modify('+600 seconds'), $issued->expiresAt);

        return $issued->code;
    }

    private function redeem(string $code): mixed
    {
        $token = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RedeemOnlinePairingCode($code))->last(HandledStamp::class)?->getResult();
        $this->entityManager()->clear();

        return $token;
    }

    private function assertNotUsable(string $code, string $why): void
    {
        try {
            $this->redeem($code);
            self::fail('refused: ' . $why);
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(OnlinePairingCodeNotUsable::class, $failed->getPrevious(), $why);
        }
    }
}
