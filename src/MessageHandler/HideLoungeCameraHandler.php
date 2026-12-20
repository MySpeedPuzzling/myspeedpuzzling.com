<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The person's camera off for the lounge (venue-parts.md §4 "As built: F2") - a host's stop stays. The row stays too,
 * turned off: the person's last choice, so "camera as it was" on any of their devices never undoes it. Answers whether
 * anything changed.
 */
#[AsMessageHandler]
readonly final class HideLoungeCameraHandler
{
    public function __construct(
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(HideLoungeCamera $message): bool
    {
        $camera = $this->onlineLoungeCameraRepository->of($message->scope, $message->participantId);

        if ($camera === null || $camera->isShown() === false || $camera->competition->id->toString() !== strtolower($message->competitionId)) {
            return false;
        }

        if ($message->unlessFromDevice !== null && $camera->presenceKey === $message->unlessFromDevice) {
            return false;
        }

        if ($message->solvedInAdvance) {
            $camera->takenOff($this->clock->now());
        } elseif ($message->byPerson) {
            $camera->turnOff($this->clock->now());
        } else {
            $this->onlineLoungeCameraRepository->delete($camera);
        }

        return true;
    }
}
