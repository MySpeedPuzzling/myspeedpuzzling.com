<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RevealPuzzleOfHiddenResult;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/hidden-results.md §18: only the dates the row kept go (Puzzle::revealWithHiddenResult()); a round that
 * keeps the puzzle secret meanwhile writes its own again (SecretPuzzleHides) - its reveal still decides. Idempotent: the
 * row keeps its flag until it is deleted.
 */
#[AsMessageHandler]
readonly final class RevealPuzzleOfHiddenResultHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private SecretPuzzleHides $secretPuzzleHides,
    ) {
    }

    public function __invoke(RevealPuzzleOfHiddenResult $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null) {
            return;
        }

        // Another waiting row of the player kept it: the row shown now takes the ownership over - it keeps it until
        // FinishHiddenResultRelease deletes it, so a release retried after a crash still knows the puzzle is its own
        if ($hiddenResult->keepsPuzzleSecret === false) {
            $owner = $this->hiddenResultRepository->puzzleSecrecyKeptBy($hiddenResult->player->id->toString(), $hiddenResult->puzzle->id->toString());

            if ($owner === null) {
                return;
            }

            $owner->giveUpPuzzleSecrecy();
            $hiddenResult->takeOverPuzzleSecrecy();
        }

        $puzzle = $hiddenResult->puzzle;
        $puzzle->revealWithHiddenResult();
        $this->secretPuzzleHides->resync($puzzle);
    }
}
