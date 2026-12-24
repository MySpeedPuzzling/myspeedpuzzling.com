<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\OnlineBroadcastSeat;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A commentator seat's participant in its day's hall (`k:{publicId}`, recorded as a member when its key was made -
 * LiveVideoKeys::commentator()) is deleted at RealtimeKit when the seat is removed (removeFromHall()) and for every seat
 * when "Broadcast" is turned off (removeAllOf() - the link seats are revoked, a host's seat stays, off the air). Called
 * after the transaction, as ProgramKeys::removeOf(); a failure is logged, RemoveFromLiveVideo retries by itself.
 */
final readonly class BroadcastSeatKeys
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private StageDays $stageDays,
        private OnlineBroadcastSeatRepository $seatRepository,
        private LiveVideoSettings $liveVideoSettings,
        private LoggerInterface $logger,
    ) {
    }

    public function removeFromHall(OnlineBroadcastSeat $seat): void
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        $competitionId = strtolower($seat->competition->id->toString());

        foreach ($this->stageDays->allOf($competitionId) as $day) {
            if (StageDays::dateOf($day)->format('Y-m-d') !== $seat->day->format('Y-m-d')) {
                continue;
            }

            try {
                $this->messageBus->dispatch(new RemoveFromLiveVideo(
                    competitionId: $competitionId,
                    participantIds: [],
                    scope: $day->scope,
                    hostIdentities: [LiveVideoIdentity::commentator($seat->publicId)],
                ));
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not take a commentator seat out of the live video', ['exception' => $exception]);
            }
        }
    }

    public function removeAllOf(string $competitionId): void
    {
        // Removed ones too: "Broadcast" off has just revoked the link seats (a seat no longer in the hall is skipped there)
        foreach ($this->seatRepository->allOf($competitionId) as $seat) {
            $this->removeFromHall($seat);
        }
    }
}
