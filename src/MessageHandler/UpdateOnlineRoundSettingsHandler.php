<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineDetectionModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The online timing settings of a round, all at once (docs/features/online-competitions/README.md) - only of a round
 * that uses online timing. The settings only: nobody's entry, link or result changes.
 *
 * Finish detection is fixed from the round's start until a Reset (OnlineRound::detectionModeLockedAt()): another mode
 * then is refused before anything changes (OnlineDetectionModeLocked); the same mode with other settings is saved. The
 * open phones are told by the controller once this is committed (OnlineRoundSettingsLiveUpdates) - never from here.
 *
 * The camera mode (join-link.md §3.1) is fixed by the same rule (OnlineRound::cameraModeLockedAt(),
 * OnlineCameraModeLocked); the simple timer forces the camera's settings off (OnlineRound::changeSettings()). A round
 * whose clock was set switched to automatic confirmation queues the round's safety net (OnlineRoundEndSafetyNet): the
 * taps made before the switch had no automatic confirmation of their own.
 */
#[AsMessageHandler]
readonly final class UpdateOnlineRoundSettingsHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
        private OnlineRoundEndSafetyNet $onlineRoundEndSafetyNet,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws OnlineRoundNotFound
     * @throws OnlineDetectionModeLocked
     * @throws OnlineCameraModeLocked
     */
    public function __invoke(UpdateOnlineRoundSettings $message): void
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId) ?? throw new OnlineRoundNotFound();

        // Checked before anything changes - a refused message leaves the entity as it was
        $now = $this->clock->now();

        if ($message->cameraMode !== null && $message->cameraMode !== $onlineRound->cameraMode && $onlineRound->cameraModeLockedAt($now)) {
            throw new OnlineCameraModeLocked();
        }

        // The simple timer has no detection - its forced `off` is no change asked for
        if ($onlineRound->usesCamera() && $message->detectionMode !== $onlineRound->detectionMode && $onlineRound->detectionModeLockedAt($now)) {
            throw new OnlineDetectionModeLocked();
        }

        $switchedToAutomatic = $message->confirmation === OnlineConfirmation::Automatic && $onlineRound->confirmsAutomatically() === false;
        $publishedItselfBefore = $onlineRound->publishesItselfNow();
        $whoMeetsWhom = [$onlineRound->videoEnabled, $onlineRound->participantsSeeEachOther, $onlineRound->studioEnabled];

        $onlineRound->changeSettings(
            detectionMode: $message->detectionMode,
            videoEnabled: $message->videoEnabled,
            participantsSeeEachOther: $message->participantsSeeEachOther,
            studioEnabled: $message->studioEnabled,
            recordingEnabled: $message->recordingEnabled,
            unfinishedMeasure: $message->unfinishedMeasure,
            missingPieceRule: $message->missingPieceRule,
            cameraMode: $message->cameraMode,
            confirmation: $message->confirmation,
        );

        if ($message->publishesItself !== null) {
            $onlineRound->changePublishing($message->publishesItself);
        }

        if ($message->unofficialDays !== null) {
            $onlineRound->changeUnofficialDays($message->unofficialDays);
        }

        if ($switchedToAutomatic) {
            // Its publishing by itself too, when that is on
            $this->onlineRoundEndSafetyNet->plan($onlineRound, $now);
        } elseif ($publishedItselfBefore === false && $onlineRound->publishesItselfNow()) {
            // Turned on after the round's clock was set (after its end too): the first ask (venue-parts.md §2)
            $this->onlineRoundEndSafetyNet->planPublishing($onlineRound, $now);
        }

        // Whom a participant may meet changed (venue.md §2.7): the open pages read the people again at once, not after
        // their minute's read
        if ($whoMeetsWhom !== [$onlineRound->videoEnabled, $onlineRound->participantsSeeEachOther, $onlineRound->studioEnabled]) {
            $this->messageBus->dispatch(
                new SignalOnlineEventPeopleChanged($onlineRound->round->competition->id->toString()),
                [new DispatchAfterCurrentBusStamp()],
            );
        }
    }
}
