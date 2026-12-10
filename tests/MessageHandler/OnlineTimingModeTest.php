<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineParticipantSettings;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * How people take part and how results are confirmed (docs/features/online-competitions/join-link.md D3, D4, §3.1,
 * §3.2): a new round is the simple timer with automatic confirmation, the simple timer forces every camera setting off,
 * the mode locks once the clock left waiting, the phones' settings carry both (and say nothing new for a camera round
 * with the review - its hash stays), and switching to automatic plans the round-end safety net.
 */
final class OnlineTimingModeTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string SECOND_ROUND = '018d0050-0000-0000-0000-0000000001a1';

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testANewlyEnabledRoundIsTheSimpleTimerWithAutomaticConfirmation(): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             VALUES (:id, :competition, 'Second Round', 45, " . TestClock::SQL_NOW . " + INTERVAL '30 days', 'second-round', 'solo')",
            ['id' => self::SECOND_ROUND, 'competition' => self::COMPETITION],
        );

        $this->messageBus->dispatch(new EnableOnlineRound(self::COMPETITION, self::SECOND_ROUND, PlayerFixture::PLAYER_ADMIN));

        $row = $this->database->fetchAssociative('SELECT * FROM online_round WHERE round_id = :round', ['round' => self::SECOND_ROUND]);
        self::assertIsArray($row);
        self::assertSame('none', $row['camera_mode']);
        self::assertSame('automatic', $row['confirmation']);
        self::assertSame('off', $row['detection_mode']);
        self::assertFalse($row['video_enabled']);
    }

    public function testTheSimpleTimerForcesEveryCameraSettingOff(): void
    {
        $this->update(
            detectionMode: OnlineDetectionMode::On,
            videoEnabled: true,
            cameraMode: OnlineCameraMode::None,
            confirmation: OnlineConfirmation::Automatic,
        );

        $row = $this->onlineRoundRow();
        self::assertSame('none', $row['camera_mode']);
        self::assertSame('automatic', $row['confirmation']);
        self::assertSame('off', $row['detection_mode']);
        self::assertFalse($row['video_enabled']);
        self::assertFalse($row['participants_see_each_other']);
        self::assertFalse($row['studio_enabled']);
        self::assertFalse($row['recording_enabled']);

        // Back to the camera: its settings are the organiser's again
        $this->update(detectionMode: OnlineDetectionMode::Shadow, videoEnabled: false, cameraMode: OnlineCameraMode::Required, confirmation: OnlineConfirmation::Review);

        $row = $this->onlineRoundRow();
        self::assertSame('required', $row['camera_mode']);
        self::assertSame('review', $row['confirmation']);
        self::assertSame('shadow', $row['detection_mode']);
    }

    public function testLeavingTheModeOutKeepsIt(): void
    {
        $this->update(detectionMode: OnlineDetectionMode::Off, videoEnabled: false, cameraMode: OnlineCameraMode::None, confirmation: OnlineConfirmation::Automatic);

        // A caller from before the join link names neither
        $this->update(detectionMode: OnlineDetectionMode::Off, videoEnabled: false);

        $row = $this->onlineRoundRow();
        self::assertSame('none', $row['camera_mode']);
        self::assertSame('automatic', $row['confirmation']);
    }

    public function testTheModeLocksOnceTheClockLeftWaiting(): void
    {
        $round = $this->onlineRound();
        $round->round->scheduleStopwatchStart(TestClock::now()->modify('+10 minutes'), TestClock::now());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        try {
            $this->update(detectionMode: OnlineDetectionMode::Off, videoEnabled: false, cameraMode: OnlineCameraMode::None);
            self::fail('The camera mode must not change after the start was set.');
        } catch (OnlineCameraModeLocked $locked) {
            self::assertSame(409, $locked->getStatusCode());
        }

        self::assertSame('required', $this->database->fetchOne('SELECT camera_mode FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]));

        // The confirmation is no part of the lock - and the same mode again is no change
        $this->update(detectionMode: OnlineDetectionMode::Off, videoEnabled: false, cameraMode: OnlineCameraMode::Required, confirmation: OnlineConfirmation::Automatic);
        self::assertSame('automatic', $this->database->fetchOne('SELECT confirmation FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]));
    }

    public function testSwitchingToAutomaticPlansTheRoundEndSafetyNet(): void
    {
        $round = $this->onlineRound();
        $round->round->startStopwatch(TestClock::now()->modify('-5 minutes'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->transport()->reset();

        $this->update(detectionMode: OnlineDetectionMode::Off, videoEnabled: false, confirmation: OnlineConfirmation::Automatic);

        $planned = array_filter(
            $this->transport()->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof AutoConfirmOnlineRound,
        );
        self::assertCount(1, $planned);
    }

    public function testThePhonesSettingsCarryTheModeOnlyWhenItIsNotTheCameraWithTheReview(): void
    {
        $onlineRound = $this->onlineRound();
        $before = OnlineParticipantSettings::of($onlineRound);
        self::assertArrayNotHasKey('camera', $before->toArray());
        self::assertArrayNotHasKey('autoConfirm', $before->toArray());

        $this->update(detectionMode: OnlineDetectionMode::Off, videoEnabled: false, cameraMode: OnlineCameraMode::None, confirmation: OnlineConfirmation::Automatic);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $after = OnlineParticipantSettings::of($this->onlineRound());
        self::assertSame('none', $after->toArray()['camera'] ?? null);
        self::assertTrue($after->toArray()['autoConfirm'] ?? null);
        self::assertNotSame($before->hash(), $after->hash(), 'the phones fetch the new settings');

        // The participant's state says so too
        $context = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        $state = self::getContainer()->get(OnlineRoundState::class)->forParticipant($context);
        self::assertSame('none', $state['round']['settings']['camera'] ?? null);
        self::assertTrue($state['round']['settings']['autoConfirm'] ?? null);
    }

    private function update(
        OnlineDetectionMode $detectionMode,
        bool $videoEnabled,
        null|OnlineCameraMode $cameraMode = null,
        null|OnlineConfirmation $confirmation = null,
    ): void {
        $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            detectionMode: $detectionMode,
            videoEnabled: $videoEnabled,
            participantsSeeEachOther: $videoEnabled,
            studioEnabled: $videoEnabled,
            recordingEnabled: $videoEnabled,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: OnlineMissingPieceRule::CompleteRequired,
            cameraMode: $cameraMode,
            confirmation: $confirmation,
        ));
    }

    private function onlineRound(): OnlineRound
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($onlineRound);

        return $onlineRound;
    }

    /**
     * @return array<string, mixed>
     */
    private function onlineRoundRow(): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        self::assertIsArray($row);

        return $row;
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
