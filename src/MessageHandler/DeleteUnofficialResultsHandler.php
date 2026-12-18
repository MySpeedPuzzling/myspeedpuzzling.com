<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteUnofficialResultPhotos;
use SpeedPuzzling\Web\Message\DeleteUnofficialResults;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Deletes unofficial results past their retention (PruneUnofficialResultsHandler): the rows, their photos after the
 * commit. Ids no longer there are skipped.
 */
#[AsMessageHandler]
readonly final class DeleteUnofficialResultsHandler
{
    public function __construct(
        private RoundUnofficialResultRepository $repository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return int rows deleted
     */
    public function __invoke(DeleteUnofficialResults $message): int
    {
        $results = $this->repository->byIds($message->resultIds);
        $photos = [];

        foreach ($results as $result) {
            if ($result->photoPath !== null) {
                $photos[] = $result->photoPath;
            }

            $this->repository->delete($result);
        }

        if ($photos !== []) {
            $this->messageBus->dispatch(new DeleteUnofficialResultPhotos($photos), [new DispatchAfterCurrentBusStamp()]);
        }

        return count($results);
    }
}
