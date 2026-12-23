<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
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
use SpeedPuzzling\Web\Results\OnlineReviewEntry;
use SpeedPuzzling\Web\Results\OnlineReviewFlag;
use SpeedPuzzling\Web\Results\OnlineReviewNote;
use SpeedPuzzling\Web\Results\RecordedOnlineEntryEvents;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryLiveSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReview;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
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
        $this->pair(self::CAMERA, self::NOTEBOOK);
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
        $this->pair(self::CAMERA, self::NOTEBOOK);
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

    /**
     * "I have not finished" in the extra time and its way back (extra-time.md): the other device fetches its state and
     * asks for the pieces too - it never sends a second stop
     */
    public function testAStopAndItsUndoReachTheOtherDevice(): void
    {
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $startMs = $this->startOnlineRound(65 * 60);
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: false, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);

        $stop = self::event('timeup.stopped', $startMs + 61 * 60_000);
        self::assertSame([OnlineRoundsFixture::ENTRY_CONNECTED], $this->record(self::NOTEBOOK, [$stop])->signalEntries);
        $undo = self::event('timeup.stopped.undone', $startMs + 62 * 60_000, ['eventId' => $stop['id']]);
        self::assertSame([OnlineRoundsFixture::ENTRY_CONNECTED], $this->record(self::NOTEBOOK, [$undo])->signalEntries);
    }

    public function testADeviceAloneHasNoRowAndNoSignal(): void
    {
        $recorded = $this->record(self::CAMERA, [self::ready(TestClock::milliseconds(), camera: true, controls: true, sound: true, paired: false)]);

        self::assertSame([], $recorded->signalEntries);
        self::assertSame([], $this->devices());
    }

    public function testEveryDeviceReadsTheFinishOfTheOtherAndTheEntrysSignalTopic(): void
    {
        $this->pair(self::CAMERA, self::NOTEBOOK);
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
        $this->pair(self::CAMERA, self::NOTEBOOK);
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
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $this->picture($nowMs - 45_000);
        $this->record(self::CAMERA, [self::event('finish.button', $nowMs - 17_000)]);
        $this->record(self::NOTEBOOK, [self::event('finish.button', $nowMs - 9_000)]);

        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus(), 'the notebook\'s tap may still be taken back');

        $this->connection->executeStatement('UPDATE online_entry_event SET client_ms = client_ms - 5000 WHERE online_entry_id = :id AND type = :type', [
            'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
            'type' => 'finish.button',
        ]);
        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus(), 'the tap whose moment counts came 22 s late - the other one in time');
        self::assertTrue($this->reviewRow()->waitsForHost);
        self::assertTrue($this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['waitsForHost'] ?? null);

        $this->everythingArrivedAfter(14_000);
        $this->autoConfirm();

        self::assertSame('confirmed', $this->reviewStatus());
        self::assertSame($nowMs - 22_000, $this->connection->fetchOne('SELECT confirmed_moment_ms FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]));
    }

    public function testAPhonePairedAfterUseOnlyThisDeviceFindsADeviceThatFilms(): void
    {
        $startMs = $this->startOnlineRound();
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);

        // "Use only this device" on the notebook: the pairing ends first, then it says it films
        $this->record(self::NOTEBOOK, [
            self::event('device.unpaired', $startMs + 60_000),
            self::ready($startMs + 60_500, camera: true, controls: true, sound: true, paired: false),
        ]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // Another phone typed its code: a Done button needs a device that films (compete_flow.js readyBlocker())
        $this->pair(self::NOTEBOOK, 'device-second-phone');
        $films = array_column($this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['devices'] ?? [], 'camera', 'deviceId');
        self::assertSame([true, false], [$films[self::NOTEBOOK] ?? null, $films[self::CAMERA] ?? null]);

        $this->record('device-second-phone', [self::ready($startMs + 90_000, camera: false, controls: true, sound: false)]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice(), 'it films on');
        $films = array_column($this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['devices'] ?? [], 'camera', 'deviceId');
        self::assertFalse($films['device-second-phone'] ?? null, 'ready as the Done button');
        self::assertTrue($films[self::NOTEBOOK] ?? null);
    }

    public function testAPhoneLetGoWhileOfflineDoesNotTakeTheEntryBackByItself(): void
    {
        $startMs = $this->startOnlineRound();
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        // After the pairing (an unpair told late never ends a newer one)
        $atMs = max($startMs, TestClock::milliseconds()) + 1_000;
        $this->record(self::NOTEBOOK, [
            self::event('device.unpaired', $atMs),
            self::ready($atMs + 500, camera: true, controls: true, sound: true, takeover: true),
        ]);
        self::assertSame([], $this->pairs() ?? [], 'the pairing ended');
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // Back online, its page knows only that the other device holds the link and calls itself the Done button of the two
        $tap = self::event('finish.button', $atMs + 10_000);
        $this->record(self::CAMERA, [$tap, self::ready($atMs + 20_000, camera: false, controls: true, sound: false)]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice(), 'the device the person kept keeps the entry');
        self::assertSame($tap['id'], $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['finish']['eventId'] ?? null, 'a real Done is never lost');

        // Whatever it says it is: still the camera, or no roles at all (an older page)
        $this->record(self::CAMERA, [self::ready($atMs + 22_000, camera: true, controls: true, sound: false)]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());
        $this->record(self::CAMERA, [self::event('device.ready', $atMs + 24_000, ['paired' => true])]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // "Use this device instead" is a choice
        $this->record(self::CAMERA, [self::ready($atMs + 30_000, camera: true, controls: true, sound: true, takeover: true)]);
        self::assertSame(self::CAMERA, $this->activeDevice());
    }

    public function testKeepPuzzlingOnOneDeviceTakesBackTheTapsOfBothAfterTheEnd(): void
    {
        $this->pair(self::CAMERA, self::NOTEBOOK);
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
        $reviewer = $this->entityManager()->find(Player::class, PlayerFixture::PLAYER_ADMIN);
        self::assertNotNull($reviewer);
        $onlineEntry = self::getContainer()->get(OnlineEntryRepository::class)->get(OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED);
        $onlineEntry->confirm($nowMs - 60_000, OnlineConfirmedSource::Button, $reviewer, TestClock::now()->modify('-9 minutes'));
        $this->entityManager()->flush();

        $this->registerMedia(OnlineMediaKind::Button, $tap['id']);
        $this->registerMedia(OnlineMediaKind::Burst, $tap['id']);
        // Asked for in the same moment as its tap is sent: the photo may get here first
        $this->registerMedia(OnlineMediaKind::Button, Uuid::uuid7()->toString());

        foreach ([OnlineMediaKind::Periodic, OnlineMediaKind::Button] as $kind) {
            try {
                $this->registerMedia($kind, null);
                self::fail('refused: ' . $kind->value);
            } catch (OnlineEntryAlreadyConfirmed) {
                // A person confirmed the result: its evidence is closed, as before two devices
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

    public function testADeviceThatWasNeverPairedWithACodeTakesTheEntryOnlyByTheChoiceOfThePerson(): void
    {
        $startMs = $this->startOnlineRound();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: true)]);
        // Claims to be one of two - nobody showed it a code: it does not push the device that films aside
        $claimed = $this->record(self::NOTEBOOK, [self::ready($startMs + 60_000, camera: false, controls: true, sound: true)]);

        self::assertFalse($claimed->activeDeviceChanged);
        self::assertSame(self::CAMERA, $this->activeDevice());
        self::assertSame([], $this->devices());
        // It is still another device of the link in the run - the review says so
        self::assertContains(OnlineReviewFlag::TAKEOVER, $this->reviewCodes());

        // "Use this device instead" takes it, as it always did
        $chosen = $this->record(self::NOTEBOOK, [self::ready($startMs + 70_000, camera: true, controls: true, sound: true, takeover: true)]);
        self::assertTrue($chosen->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());
        self::assertSame([], $this->reviewRow()->notes);
    }

    /**
     * A page ready by itself (ready-step.md: at the countdown of a page that never tapped, in the lobby of a round without
     * the step) never takes the entry from the device that holds it - a pair's other phone, the person's other device:
     * only one competes, and the review sees no takeover. An entry nobody holds it takes; the person's tap still does.
     */
    public function testAPageReadyByItselfNeverTakesTheEntryFromTheDeviceThatHoldsIt(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($startMs - 9_000, camera: true, controls: true, sound: true, paired: false)]);
        $readyAt = fn (): mixed => $this->connection->fetchOne('SELECT ready_at FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $before = $readyAt();

        $kept = $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 3_000, cameraOk: true)]);
        self::assertFalse($kept->activeDeviceChanged);
        self::assertSame(self::CAMERA, $this->activeDevice());
        self::assertSame($before, $readyAt(), 'the holder\'s ready and clock stay');

        // The one that holds it solves and is done: one device of the run, the result comes by itself
        $this->picture($nowMs - 60_000);
        $this->record(self::CAMERA, [self::event('finish.button', $nowMs - 40_000)]);
        $this->everythingArrivedAfter(300);
        self::assertNotContains(OnlineReviewFlag::TAKEOVER, $this->reviewCodes());
        self::assertNotContains(OnlineReviewFlag::NO_CAMERA, $this->reviewCodes());
        $this->autoConfirm();
        self::assertSame('confirmed', $this->reviewStatus());

        // "Use this device instead" on that page is the person's choice - it takes the entry, as it always did
        $chosen = $this->record(self::NOTEBOOK, [self::ready($nowMs - 10_000, camera: true, controls: true, sound: true, paired: false, takeover: true)]);
        self::assertTrue($chosen->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());
    }

    public function testAPageReadyByItselfTakesAnEntryNobodyHolds(): void
    {
        $startMs = $this->startOnlineRound();
        $this->connection->executeStatement('UPDATE online_entry SET active_device_id = NULL, ready_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->clear();

        $taken = $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 3_000, cameraOk: true)]);
        self::assertTrue($taken->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // The other phone that was ready by itself a moment later follows it
        $kept = $this->record(self::CAMERA, [self::readyByItself($startMs - 2_000, cameraOk: true)]);
        self::assertFalse($kept->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());
    }

    /**
     * Jan, 2026-12-21: a camera round whose page got ready by itself at GO without its camera on goes to the running
     * screen with "Turn on your camera" - Done works, and the result waits for a host's check, never confirmed by itself
     */
    public function testACameraRoundReadyByItselfWithoutTheCameraWaitsForAHost(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        // Never ready before (a page that was ready never gets ready by itself)
        $this->connection->executeStatement("DELETE FROM online_entry_event WHERE type = 'device.ready' AND online_entry_id = :id", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->record(self::CAMERA, [self::readyByItself($startMs + 2_000, cameraOk: false)]);
        // The same page tells its roles again (the sound, a mode change) - still without the camera: no `auto` on it
        $this->record(self::CAMERA, [self::event('device.ready', $startMs + 5_000, ['takeover' => false, 'paired' => false, 'roles' => ['camera' => true, 'controls' => true, 'sound' => false], 'camera' => ['ok' => false]])]);
        // The camera came on later: pictures around the finish all the same
        $this->picture($nowMs - 60_000);
        $this->record(self::CAMERA, [self::event('finish.button', $nowMs - 40_000)]);
        $this->everythingArrivedAfter(300);

        self::assertContains(OnlineReviewFlag::NO_CAMERA, $this->reviewCodes(), 'a re-announced ready without the camera does not film');
        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus());

        // A ready that says its camera is on films, as it always did
        $this->connection->executeStatement("DELETE FROM online_entry_event WHERE type = 'device.ready' AND online_entry_id = :id", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->clear();
        $this->record(self::CAMERA, [self::event('device.ready', $startMs + 2_000, ['takeover' => false, 'camera' => ['ok' => true]])]);
        $this->everythingArrivedAfter(300);
        self::assertNotContains(OnlineReviewFlag::NO_CAMERA, $this->reviewCodes());
    }

    /**
     * Two phones of one entry ready by themselves at the same moment (ready-step.md): the entry's row is locked, so the
     * first recorded holds it and the second follows - unless the second films and the first got ready without its
     * camera (before the start). The review replays the readies in the server's order: no takeover for the race.
     */
    public function testTwoPagesReadyByThemselvesAtOnceLeaveOneHolderAndNoTakeover(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->connection->executeStatement("DELETE FROM online_entry_event WHERE type = 'device.ready' AND online_entry_id = :id", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->connection->executeStatement('UPDATE online_entry SET active_device_id = NULL, ready_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->clear();

        // The notebook's ready came second on its own clock but reached the server first: it holds the entry
        $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 3_000, cameraOk: true)]);
        $kept = $this->record(self::CAMERA, [self::readyByItself($startMs - 3_400, cameraOk: true)]);
        self::assertFalse($kept->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // Only the holder competes: one device of the run, nothing to look at
        $this->picture($nowMs - 60_000);
        $this->record(self::NOTEBOOK, [self::event('finish.button', $nowMs - 40_000)]);
        $this->everythingArrivedAfter(300);
        // ... the notebook's ready arrived first, the camera phone's 50 ms after it
        $this->connection->executeStatement("UPDATE online_entry_event SET received_at_ms = :ms WHERE online_entry_id = :id AND type = 'device.ready' AND device_id = :device", [
            'ms' => $startMs - 3_000 + 350,
            'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
            'device' => self::CAMERA,
        ]);
        self::assertNotContains(OnlineReviewFlag::TAKEOVER, $this->reviewCodes(), 'the replay keeps the server\'s order');

        // Never once the run started (the camera preference: testAReadyByItselfWithTheCameraTakesTheEntryOnlyBeforeTheStartByBothClocks)
        $this->connection->executeStatement("DELETE FROM online_entry_event WHERE online_entry_id = :id AND type IN ('device.ready', 'finish.button')", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->connection->executeStatement('UPDATE online_entry SET active_device_id = NULL, ready_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->clear();
        $this->record(self::CAMERA, [self::readyByItself($startMs - 1_000, cameraOk: false)]);
        $this->record(self::NOTEBOOK, [self::readyByItself($startMs + 1_000, cameraOk: true)]);
        self::assertSame(self::CAMERA, $this->activeDevice(), 'mid-run nobody\'s place is taken');
    }

    /**
     * Of two phones ready by themselves, the one that films takes the entry from one without its camera - only before the
     * start by both clocks (the phone's moment and the server's arrival): a phone whose clock was never synced, seconds
     * behind, must not take it mid-run from the one solving. And the review never counts the ready the server kept as
     * the one filming: the holder had no camera, so the result waits for a host (`no_camera`).
     */
    public function testAReadyByItselfWithTheCameraTakesTheEntryOnlyBeforeTheStartByBothClocks(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $clock = self::getContainer()->get(\Symfony\Component\Clock\ClockInterface::class);
        $startsAt = TestClock::now()->setTimestamp(TestClock::now()->getTimestamp() + 120);
        $this->onlineRound()->scheduleStopwatchStart($startsAt, TestClock::now(), true);
        $this->entityManager()->flush();
        $startMs = $startsAt->getTimestamp() * 1000;
        $resetReadies = function (): void {
            $this->connection->executeStatement("DELETE FROM online_entry_event WHERE online_entry_id = :id AND type IN ('device.ready', 'finish.button')", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
            $this->connection->executeStatement('UPDATE online_entry SET active_device_id = NULL, ready_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
            $this->entityManager()->clear();
        };

        // Before the start by both clocks: the page that films takes it from one ready by itself without its camera
        $resetReadies();
        $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 3_000, cameraOk: false)]);
        $taken = $this->record(self::CAMERA, [self::readyByItself($startMs - 2_900, cameraOk: true)]);
        self::assertTrue($taken->activeDeviceChanged);
        self::assertSame(self::CAMERA, $this->activeDevice());
        // ... never the other way round
        $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 2_000, cameraOk: true)]);
        self::assertSame(self::CAMERA, $this->activeDevice());

        // A phone's clock 5 s behind (never synced): its ready says "before the start" but reaches the server a minute
        // into the run - the notebook solving keeps the entry
        $resetReadies();
        $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 3_000, cameraOk: false)]);
        $clock->sleep(180);
        $arrivedMs = $startMs + 60_000;
        // Its clock says half a second before GO
        $kept = $this->record(self::CAMERA, [self::readyByItself($startMs - 500, cameraOk: true)]);
        self::assertFalse($kept->activeDeviceChanged);
        self::assertSame(self::NOTEBOOK, $this->activeDevice(), 'mid-run nobody\'s place is taken, whatever the phone\'s clock says');
        // ... and its next ready by itself, now in the run on its own clock too, is kept the same
        $this->record(self::CAMERA, [self::readyByItself($startMs + 30_000, cameraOk: true)]);
        self::assertSame(self::NOTEBOOK, $this->activeDevice());

        // The review: the camera phone only followed - its camera never filmed for the entry. The notebook competed
        // without one: `no_camera`, the result waits for a host (and no `takeover`: the server kept that ready)
        $this->picture($startMs + 20_000);
        $this->record(self::NOTEBOOK, [self::event('finish.button', $startMs + 40_000)]);
        $this->everythingArrivedAfter(300);
        $this->connection->executeStatement("UPDATE online_entry_event SET received_at_ms = :ms WHERE online_entry_id = :id AND type = 'device.ready' AND device_id = :device", [
            'ms' => $arrivedMs,
            'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
            'device' => self::CAMERA,
        ]);
        $codes = $this->reviewCodes();
        self::assertContains(OnlineReviewFlag::NO_CAMERA, $codes, 'a kept ready never counts as the one filming');
        // The kept readies (one of them in the run on the phone's clock) are no device of the run: one device, no takeover
        self::assertNotContains(OnlineReviewFlag::TAKEOVER, $codes, 'a ready the server kept took nothing over');
        $this->autoConfirm();
        self::assertNotSame('confirmed', $this->reviewStatus());
    }

    public function testInASimpleTimerRoundAReadyByItselfHasNoCameraToMiss(): void
    {
        $this->connection->executeStatement("UPDATE online_round SET camera_mode = 'none', confirmation = 'automatic' WHERE round_id = :round", ['round' => self::ROUND]);
        $this->entityManager()->clear();
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::readyByItself($startMs + 2_000, cameraOk: false)]);
        $this->record(self::CAMERA, [self::event('finish.button', $nowMs - 40_000)]);
        $this->everythingArrivedAfter(300);

        self::assertNotContains(OnlineReviewFlag::NO_CAMERA, $this->reviewCodes());
        $this->autoConfirm();
        self::assertSame('confirmed', $this->reviewStatus());
    }

    /**
     * Two batches with a `device.ready` of one entry are decided one after the other (ready-step.md): the batch takes
     * the online entry's row lock before it reads who holds it. Another request holding it (not committed yet) is a
     * second database connection; this test's statements give up after 200 ms instead of waiting.
     */
    public function testAReadyWaitsForTheEntryLockedByAnotherBatch(): void
    {
        $startMs = $this->startOnlineRound();
        $databaseUrl = $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($databaseUrl);
        $url = parse_url($databaseUrl);
        self::assertIsArray($url);
        $otherRequest = new \PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $url['host'] ?? 'postgres', $url['port'] ?? 5432, ltrim($url['path'] ?? '', '/')),
            $url['user'] ?? null,
            $url['pass'] ?? null,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $otherRequest->beginTransaction();
        $otherRequest->query(sprintf("SELECT id FROM online_entry WHERE id = '%s' FOR UPDATE", OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED));
        $this->connection->executeStatement("SET LOCAL lock_timeout = '200ms'");
        $waited = null;

        try {
            $this->record(self::NOTEBOOK, [self::readyByItself($startMs - 3_000, cameraOk: true)]);
        } catch (HandlerFailedException $exception) {
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \Doctrine\DBAL\Exception\DriverException && $cause->getSQLState() === '55P03') {
                    $waited = $cause->getQuery()?->getSQL();
                }
            }
        } finally {
            $otherRequest->rollBack();
        }

        self::assertIsString($waited, 'the ready waited for the entry\'s row lock');
        self::assertStringContainsString('online_entry', $waited);
        self::assertStringContainsString('FOR UPDATE', $waited);
    }

    /**
     * A page ready by itself after the 4 s without the clock's sync (ready-step.md) and a Done on that clock, still
     * never synced: how far off the time is nobody knows - a host decides
     */
    public function testADoneOnAClockNeverSyncedWaitsForAHost(): void
    {
        $this->connection->executeStatement("UPDATE online_round SET camera_mode = 'none', confirmation = 'automatic' WHERE round_id = :round", ['round' => self::ROUND]);
        $this->entityManager()->clear();
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $unsynced = static fn (array $event): array => ['rttMs' => null] + $event;
        $ready = self::event('device.ready', $startMs + 2_000, [
            'takeover' => false,
            'auto' => true,
            'paired' => false,
            'roles' => ['camera' => true, 'controls' => true, 'sound' => true],
            'camera' => ['ok' => false],
            'clock' => ['offsetMs' => 0, 'rttMs' => null, 'errorMs' => null],
        ]);
        $this->record(self::CAMERA, [$unsynced($ready)]);
        $this->record(self::CAMERA, [$unsynced(self::event('finish.button', $nowMs - 40_000))]);
        $this->everythingArrivedAfter(300);

        self::assertContains(OnlineReviewFlag::CLOCK_UNSURE, $this->reviewCodes());
        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus());
    }

    public function testADevicePairedElsewhereDoesNotJoinThePairOfTheEntry(): void
    {
        $startMs = $this->startOnlineRound();
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->pair('helper-1', 'helper-2');
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: true)]);
        $this->record('helper-1', [self::ready($startMs + 60_000, camera: true, controls: true, sound: true)]);

        self::assertSame([[self::CAMERA, false, true, true]], $this->devices());
        self::assertContains(OnlineReviewFlag::TAKEOVER, $this->reviewCodes());
    }

    public function testThePhoneThatWasReadyBeforeItWasPairedJoinsThePairWithItsPartnersFirstReady(): void
    {
        $startMs = $this->startOnlineRound();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: true, paired: false)]);
        self::assertSame([], $this->devices());

        // The phone is never heard of again - the notebook films on
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->record(self::NOTEBOOK, [self::ready($startMs + 60_000, camera: true, controls: true, sound: true)]);

        self::assertSame([
            [self::NOTEBOOK, true, true, true],
            [self::CAMERA, false, true, false],
        ], $this->devices());
        self::assertNotContains(OnlineReviewFlag::TAKEOVER, $this->reviewCodes());
    }

    public function testTheCameraMovingBetweenPairedDevicesIsACalmNoteAndTheResultStillComesByItself(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: false, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs + 600_000, camera: true, controls: true, sound: true)]);
        $this->picture($nowMs - 60_000);
        $this->record(self::NOTEBOOK, [self::event('finish.button', $nowMs - 40_000)]);
        $this->everythingArrivedAfter(300);

        $row = $this->reviewRow();
        self::assertNotContains(OnlineReviewFlag::TAKEOVER, $this->reviewCodes());
        self::assertEquals([new OnlineReviewNote(OnlineReviewNote::CAMERA_MOVED, $startMs + 600_000)], $row->notes);

        $this->autoConfirm();
        self::assertSame('confirmed', $this->reviewStatus());
    }

    public function testInASimpleTimerRoundTheDoneButtonAloneIsReady(): void
    {
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $startMs = $this->startOnlineRound();
        $this->connection->executeStatement('UPDATE online_entry SET ready_at = NULL');
        $this->entityManager()->clear();
        $this->record(self::NOTEBOOK, [self::ready($startMs - 9_000, camera: false, controls: true, sound: true)]);
        $readyAt = fn (): mixed => $this->connection->fetchOne('SELECT ready_at FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        self::assertNull($readyAt(), 'a camera round: the one that films is ready');

        $this->connection->executeStatement('UPDATE online_round SET camera_mode = :none', ['none' => 'none']);
        $this->entityManager()->clear();
        $this->record(self::NOTEBOOK, [self::ready($startMs - 5_000, camera: false, controls: true, sound: true)]);
        self::assertNotNull($readyAt());
        self::assertNotSame(self::NOTEBOOK, $this->activeDevice(), 'it never holds the entry all the same');
    }

    public function testACameraRoundNobodyFilmedWaitsForAPerson(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->pair(self::CAMERA, self::NOTEBOOK);
        // Both say they are only the Done button - the page refuses that, a changed one might not
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: false, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $this->record(self::NOTEBOOK, [self::event('finish.button', TestClock::milliseconds() - 40_000)]);
        $this->everythingArrivedAfter(300);

        self::assertNull($this->activeDevice());
        self::assertContains(OnlineReviewFlag::NO_CAMERA, $this->reviewCodes());

        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus());
    }

    public function testARealTapAfterAnUndoOnTheOtherDeviceIsTheFinishEveryDeviceReads(): void
    {
        $startMs = $this->startOnlineRound();
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($startMs - 4_000, camera: false, controls: true, sound: true)]);
        $mistake = self::event('finish.button', $startMs + 100_000);
        $this->record(self::CAMERA, [$mistake, self::event('finish.button.undone', $startMs + 102_000, ['eventId' => $mistake['id']])]);
        $real = self::event('finish.button', $startMs + 107_000);
        $this->record(self::NOTEBOOK, [$real]);

        $entry = $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry'];
        self::assertIsArray($entry);
        self::assertSame($real['id'], $entry['finish']['eventId'] ?? null);
        self::assertSame([$startMs + 102_000, null], array_column($entry['runTaps'], 'takenBackAtMs'));
        self::assertSame($startMs + 107_000, $this->reviewRow()->suggestion->momentMs);
        self::assertNotContains(OnlineReviewFlag::SEVERAL_TAPS, $this->reviewCodes());
    }

    public function testADeviceAloneIsConfirmedFromTheSuggestedTapAsBeforeTwoDevices(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->detectionMode(OnlineDetectionMode::On);
        $startMs = $this->startOnlineRound();
        $this->record(self::CAMERA, [self::ready($startMs - 5_000, camera: true, controls: true, sound: true, paired: false)]);
        $first = self::event('finish.button', $startMs + 100_000);
        $this->record(self::CAMERA, [
            $first,
            self::finishCandidateEvent($startMs + 600_000),
            self::event('finish.button.continued', $startMs + 120_000, ['eventId' => $first['id']]),
            self::event('finish.button', $startMs + 590_000),
        ]);
        $this->everythingArrivedAfter(300);

        // With detection on the review suggests the first tap - the participant went on from it, so a person decides
        self::assertSame($startMs + 100_000, $this->reviewRow()->suggestion->momentMs);
        $this->autoConfirm();
        self::assertSame('pending', $this->reviewStatus());
    }

    public function testADeviceAloneWithTwoTapsAndDetectionOnIsConfirmedAtTheSuggestedOne(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->detectionMode(OnlineDetectionMode::On);
        $startMs = $this->startOnlineRound();
        $this->record(self::CAMERA, [
            self::ready($startMs - 5_000, camera: true, controls: true, sound: true, paired: false),
            self::event('finish.button', $startMs + 100_000),
            self::event('finish.button', $startMs + 300_000),
            self::finishCandidateEvent($startMs + 600_000),
        ]);
        $this->everythingArrivedAfter(300);
        $this->picture($startMs + 90_000);

        $this->autoConfirm();
        self::assertSame('confirmed', $this->reviewStatus());
        self::assertSame($startMs + 100_000, $this->connection->fetchOne('SELECT confirmed_moment_ms FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]));
    }

    public function testWhoIsPairedIsWhatTheCodesSayForTheLinkAsItIsNow(): void
    {
        self::assertSame([], $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['pairs'] ?? null);

        $this->pair(self::CAMERA, self::NOTEBOOK);
        self::assertContains(
            OnlineEntryLiveSignal::topic(OnlineRoundsFixture::ENTRY_CONNECTED),
            $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['mercure']['topics'] ?? [],
            'a Done button waiting for the camera device hears that it is ready',
        );
        // Its own code, and a page that did not say which device it is: the link opens, nothing is paired
        $this->redeem($this->pairingCode(self::OLIVIA), self::CAMERA);
        $this->redeem($this->pairingCode(self::OLIVIA), null);
        self::assertSame([[self::CAMERA, self::NOTEBOOK]], $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['pairs'] ?? null);

        self::getContainer()->get(CompetitionParticipantRepository::class)->get(self::OLIVIA)->onlineToken = 'NewTokenAfterRegenerat';
        $this->entityManager()->flush();
        self::assertSame([], $this->stateOf('NewTokenAfterRegenerat')['entry']['pairs'] ?? null, 'a link made anew starts alone');
    }

    /**
     * "Use only this device": the pairing is over for both, whichever of them says so; the rows of who filmed stay for the
     * review
     */
    public function testUsingOnlyOneDeviceEndsThePairingForBoth(): void
    {
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($nowMs + 1_000, camera: true, controls: false, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($nowMs + 2_000, camera: false, controls: true, sound: true)]);

        // As the page does it (compete_controller.js filmHere('alone')): the pairing ends, then a ready the person chose
        $alone = $this->record(self::NOTEBOOK, [
            self::event('device.unpaired', $nowMs + 3_000),
            self::ready($nowMs + 3_000, camera: true, controls: true, sound: true, takeover: true),
        ]);

        self::assertSame([OnlineRoundsFixture::ENTRY_CONNECTED], $alone->signalEntries, 'the other device hears of it');
        self::assertSame([], $this->pairs());
        self::assertSame(self::NOTEBOOK, $this->activeDevice());
        self::assertCount(2, $this->devices());

        // The other one is a stranger now: it takes the entry only as any device would - by being used instead
        $instead = $this->record(self::CAMERA, [self::ready($nowMs + 4_000, camera: true, controls: true, sound: true, takeover: true)]);
        self::assertTrue($instead->activeDeviceChanged);
        self::assertSame(self::CAMERA, $this->activeDevice());
    }

    public function testAnUnpairToldLateDoesNotEndAPairingMadeAfterIt(): void
    {
        $beforeMs = TestClock::milliseconds() - 60_000;
        $this->pair(self::CAMERA, self::NOTEBOOK);

        $this->record(self::CAMERA, [self::event('device.unpaired', $beforeMs)]);
        self::assertSame([[self::CAMERA, self::NOTEBOOK]], $this->pairs());

        // A device that is in no pairing ends none
        $this->record('a-stranger', [self::event('device.unpaired', TestClock::milliseconds() + 1_000)]);
        self::assertSame([[self::CAMERA, self::NOTEBOOK]], $this->pairs());
    }

    /**
     * A device that dies: the other one reads when it was last heard of - from the heartbeats, which touch no database
     */
    public function testEveryDeviceReadsWhenTheOtherWasLastHeardOf(): void
    {
        $this->pair(self::CAMERA, self::NOTEBOOK);
        $nowMs = TestClock::milliseconds();
        $this->record(self::CAMERA, [self::ready($nowMs - 200_000, camera: true, controls: false, sound: false)]);
        $this->record(self::NOTEBOOK, [self::ready($nowMs - 199_000, camera: false, controls: true, sound: true)]);
        $presence = self::getContainer()->get(OnlinePresence::class);
        // The notebook holds no entry and is still heard of
        $presence->beat(self::ROUND, self::OLIVIA, ['deviceId' => self::CAMERA, 'visible' => true], $nowMs + 60_000);
        $presence->beat(self::ROUND, self::OLIVIA, ['deviceId' => self::NOTEBOOK, 'visible' => true], $nowMs + 90_000, holdsEntry: false);

        $seen = [];

        foreach ($this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['devices'] ?? [] as $device) {
            $seen[$device['deviceId']] = $device['lastSeenMs'];
        }

        self::assertSame($nowMs + 60_000, $seen[self::CAMERA] ?? null);
        self::assertSame($nowMs + 90_000, $seen[self::NOTEBOOK] ?? null);
    }

    /**
     * @return null|list<array{string, string}>
     */
    private function pairs(): null|array
    {
        return $this->stateOf(OnlineRoundsFixture::TOKEN_CONNECTED)['entry']['pairs'] ?? null;
    }

    private function pair(string $shown, string $typed): void
    {
        $this->redeem($this->pairingCode(self::OLIVIA, $shown), $typed);
    }

    private function reviewRow(): OnlineReviewEntry
    {
        $row = self::getContainer()->get(OnlineReview::class)->row($this->onlineRound(), self::OLIVIA, $this->detection());
        self::assertNotNull($row);

        return $row;
    }

    /**
     * @return list<string>
     */
    private function reviewCodes(): array
    {
        return array_map(static fn (OnlineReviewFlag $flag): string => $flag->code, $this->reviewRow()->flags);
    }

    private function detection(): OnlineDetectionMode
    {
        return self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND)->detectionMode ?? OnlineDetectionMode::Off;
    }

    /**
     * @return array<string, mixed>
     */
    private static function finishCandidateEvent(int $clientMs): array
    {
        return self::event('finish.candidate', $clientMs, ['score' => 0.9]);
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
    private static function ready(int $clientMs, bool $camera, bool $controls, bool $sound, bool $paired = true, bool $takeover = false): array
    {
        return self::event('device.ready', $clientMs, ['takeover' => $takeover, 'paired' => $paired, 'roles' => ['camera' => $camera, 'controls' => $controls, 'sound' => $sound]]);
    }

    /**
     * The `device.ready` a page sends by itself (ready-step.md) - a device alone, as the compete page sends it
     *
     * @return array<string, mixed>
     */
    private static function readyByItself(int $clientMs, bool $cameraOk): array
    {
        return self::event('device.ready', $clientMs, ['takeover' => false, 'auto' => true, 'paired' => false, 'roles' => ['camera' => true, 'controls' => true, 'sound' => true], 'camera' => ['ok' => $cameraOk]]);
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

    /**
     * The stored events as if each had reached the server so long after its own moment
     */
    private function everythingArrivedAfter(int $ms): void
    {
        $this->connection->executeStatement('UPDATE online_entry_event SET received_at_ms = client_ms + :ms WHERE online_entry_id = :id', [
            'ms' => $ms,
            'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
        ]);
    }

    /**
     * A periodic picture of the camera device, in the store
     */
    private function picture(int $takenMs): void
    {
        $this->evidence($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineMediaKind::Periodic, $takenMs, verified: true);
        $this->entityManager()->clear();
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

    private function pairingCode(string $participantId, string $deviceId = self::CAMERA): string
    {
        $issued = self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateOnlinePairingCode($participantId, $deviceId))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(OnlinePairingCodeIssued::class, $issued);
        self::assertEquals(TestClock::now()->modify('+600 seconds'), $issued->expiresAt);

        return $issued->code;
    }

    private function redeem(string $code, null|string $deviceId = self::NOTEBOOK): mixed
    {
        $token = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RedeemOnlinePairingCode($code, $deviceId))->last(HandledStamp::class)?->getResult();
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
