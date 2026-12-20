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
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSetUp;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The online timing settings of a round, all at once - the rules are OnlineRoundSetUp::changeSettings()
 * (docs/features/online-competitions/README.md) - only of a round that uses online timing. The settings only: nobody's
 * entry, link or result changes.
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
        private OnlineRoundSetUp $onlineRoundSetUp,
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

        // Whom a participant may meet changed (venue.md §2.7): the open pages read the people again at once, not after
        // their minute's read
        if ($this->onlineRoundSetUp->changeSettings($onlineRound, $message, $this->clock->now())) {
            $this->messageBus->dispatch(
                new SignalOnlineEventPeopleChanged($onlineRound->round->competition->id->toString()),
                [new DispatchAfterCurrentBusStamp()],
            );
        }
    }
}
