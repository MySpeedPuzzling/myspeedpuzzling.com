<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\KeepPuzzleOfHiddenResultSecret;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/hidden-results.md §18: the puzzle the release revealed goes back to the far future, the row owns it
 * again. A puzzle a round keeps secret meanwhile keeps the round's dates (the row still owns its part); one approved
 * or in use otherwise is not this row's any more.
 */
#[AsMessageHandler]
readonly final class KeepPuzzleOfHiddenResultSecretHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private SecretPuzzleHides $secretPuzzleHides,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(KeepPuzzleOfHiddenResultSecret $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null) {
            return;
        }

        $puzzle = $hiddenResult->puzzle;

        if ($puzzle->approved || $puzzle->addedByUser?->id->equals($hiddenResult->player->id) !== true) {
            return;
        }

        if ($puzzle->isHiddenAt($this->clock->now()) === false && $this->secretPuzzleHides->rowsOf($puzzle) === []) {
            $puzzle->keepSecretForHiddenResult();
        }

        $hiddenResult->takeOverPuzzleSecrecy();
    }
}
