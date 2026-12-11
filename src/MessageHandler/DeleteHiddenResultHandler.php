<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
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
    ) {
    }

    /**
     * @throws HiddenResultNotFound
     */
    public function __invoke(DeleteHiddenResult $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($message->hiddenResultId, $message->playerId);
        $paths = $hiddenResult->payload()->storedPaths();

        $this->hiddenResultRepository->delete($hiddenResult);

        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteHiddenResultObjects($paths));
        }
    }
}
