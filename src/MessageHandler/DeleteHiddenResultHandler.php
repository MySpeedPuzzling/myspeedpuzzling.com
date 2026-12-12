<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Its tracker deletes a hidden result: it never becomes a result. Its notification goes with it (ON DELETE CASCADE),
 * its photos after the commit.
 */
#[AsMessageHandler]
readonly final class DeleteHiddenResultHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        private SecretPuzzleHides $secretPuzzleHides,
    ) {
    }

    /**
     * @throws HiddenResultNotFound
     */
    public function __invoke(DeleteHiddenResult $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($message->hiddenResultId, $message->playerId);
        $payload = $hiddenResult->readablePayload();
        $paths = $payload?->storedPaths() ?? [];

        // A stored form this code can not read is still the owner's to delete - its photos (if any) stay in storage
        if ($payload === null) {
            $this->logger->warning('A hidden result with a stored form that can not be read was deleted - its photos stay', [
                'hidden_result_id' => $message->hiddenResultId,
            ]);
        }

        // The row owned its new puzzle's secrecy (docs/features/hidden-results.md §18): the player's earliest other
        // waiting row of that puzzle takes it over; with none the puzzle stays secret to its date - the later of the
        // row's moment and the longest wait it could have had - then it is a normal unapproved puzzle
        if ($hiddenResult->keepsPuzzleSecret) {
            $heir = null;

            foreach ($this->hiddenResultRepository->trackedBy($message->playerId) as $other) {
                if (
                    $other->id->equals($hiddenResult->id) === false
                    && $other->puzzle->id->equals($hiddenResult->puzzle->id)
                    && ($heir === null || $other->createdAt < $heir->createdAt)
                ) {
                    $heir = $other;
                }
            }

            if ($heir !== null) {
                $heir->takeOverPuzzleSecrecy();
            } else {
                $hiddenResult->letGoOfPuzzleSecrecy($this->secretPuzzleHides->rowsOf($hiddenResult->puzzle) !== []);
            }
        }

        $this->hiddenResultRepository->delete($hiddenResult);

        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteHiddenResultObjects($paths));
        }
    }
}
