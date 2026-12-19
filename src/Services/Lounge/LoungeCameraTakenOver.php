<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Another device of the link holds the entry's camera now (`device.ready` on it, the events controller after the commit):
 * a lounge camera turned on from the device before goes off (venue-parts.md §4 "As built: F2"). Both devices are in the
 * day's room under the person's one video id - listed for the phone, the laptop's puzzle camera would be shown to the
 * lounge for as long as the phone's page stays open, while the laptop says "Show my camera". Kept as their Off: only
 * their own tap shows a camera again. Never fails the events' answer - and nothing depends on it: the venue answer itself
 * leaves out a camera of a device that does not hold the entry any more (LoungeCameraDevices), this only tells the pages
 * at once.
 */
final readonly class LoungeCameraTakenOver
{
    public function __construct(
        private LoungeAccess $loungeAccess,
        private LoungeSignal $loungeSignal,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function by(OnlineAccessContext $access, string $deviceId): void
    {
        try {
            $day = $this->loungeAccess->dayOf($access);

            if ($day === null) {
                return;
            }

            $hidden = $this->messageBus->dispatch(new HideLoungeCamera(
                $access->competition->id->toString(),
                $day->scope,
                $access->participant->id->toString(),
                unlessFromDevice: $deviceId,
            ))->last(HandledStamp::class)?->getResult();

            if ($hidden === true) {
                $this->loungeSignal->venueChanged($day);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not turn off a lounge camera of the device before', ['exception' => $exception]);
        }
    }
}
