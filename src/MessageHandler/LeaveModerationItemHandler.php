<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\LeaveModerationItem;
use SpeedPuzzling\Web\Repository\ModerationPresenceRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class LeaveModerationItemHandler
{
    public function __construct(
        private ModerationPresenceRepository $moderationPresenceRepository,
    ) {
    }

    public function __invoke(LeaveModerationItem $message): void
    {
        $presence = $this->moderationPresenceRepository->findOf($message->playerId, $message->subject, $message->subjectId);

        if ($presence !== null) {
            $this->moderationPresenceRepository->delete($presence);
        }
    }
}
