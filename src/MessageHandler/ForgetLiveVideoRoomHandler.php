<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\ForgetLiveVideoRoom;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The room's participants go with it (ON DELETE CASCADE)
 */
#[AsMessageHandler]
readonly final class ForgetLiveVideoRoomHandler
{
    public function __construct(
        private LiveVideoRoomRepository $liveVideoRoomRepository,
    ) {
    }

    public function __invoke(ForgetLiveVideoRoom $message): void
    {
        $room = $this->liveVideoRoomRepository->find($message->roomId);

        if ($room !== null) {
            $this->liveVideoRoomRepository->delete($room);
        }
    }
}
