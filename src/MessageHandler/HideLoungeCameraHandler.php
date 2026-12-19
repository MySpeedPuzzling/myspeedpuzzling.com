<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The person's camera off for the lounge (venue-parts.md §4 "As built: F2") - a host's stop stays. Answers whether
 * anything changed.
 */
#[AsMessageHandler]
readonly final class HideLoungeCameraHandler
{
    public function __construct(
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
    ) {
    }

    public function __invoke(HideLoungeCamera $message): bool
    {
        $camera = $this->onlineLoungeCameraRepository->of($message->scope, $message->participantId);

        if ($camera === null || $camera->isShown() === false || $camera->competition->id->toString() !== strtolower($message->competitionId)) {
            return false;
        }

        $this->onlineLoungeCameraRepository->delete($camera);

        return true;
    }
}
