<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Another device of the link holds the entry now ("Use only this device", "Use this device instead", "Film with this
 * device" - a `device.ready` that moved it; the events controller after the commit, docs/TODO.md `venue-devices`): a
 * studio guest's device before must not stay on air with its key. Their participant in the studio is deleted - the one
 * per person and room, so every connection and key of theirs there ends, as after a "Thank you" (RemoveFromLiveVideo,
 * retried from the queue when RealtimeKit fails). The invitation stays `joined`: the device that holds the entry now goes
 * back on air with a key of its own ("Go back to the studio" - nobody goes on air without a tap). A statement only when
 * the entry moved, never on a plain ready; nothing fails the events' answer.
 */
final readonly class StudioGuestTakenOver
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
        private LiveVideoSettings $liveVideoSettings,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function by(OnlineAccessContext $access): void
    {
        if ($access->round === null || $access->onlineRound?->videoEnabled !== true || $this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        try {
            $roundId = $access->round->id->toString();
            $invite = $this->studioInviteRepository->latestOf($roundId, $access->participant->id->toString());

            if ($invite === null || $invite->status !== StudioInviteStatus::Joined) {
                return;
            }

            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $access->competition->id->toString(),
                participantIds: [$access->participant->id->toString()],
                scope: LiveVideoScope::studio($roundId)->value,
            ));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not end the studio key of the device before - it may stay on air', ['exception' => $exception]);
        }
    }
}
