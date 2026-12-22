<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteUnofficialResultPhotos;
use SpeedPuzzling\Web\Message\KeepUnofficialResultsLikeOfficialOnes;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Accepted unofficial results past their 90 days (PruneUnofficialResultsHandler): each keeps only what the public results
 * show (RoundUnofficialResult::keepOnlyWhatIsPublic()), their photos are deleted after the commit. Ids no longer there,
 * and a row that is not accepted (any more), are skipped.
 */
#[AsMessageHandler]
readonly final class KeepUnofficialResultsLikeOfficialOnesHandler
{
    public function __construct(
        private RoundUnofficialResultRepository $repository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return int rows trimmed
     */
    public function __invoke(KeepUnofficialResultsLikeOfficialOnes $message): int
    {
        $photos = [];
        $trimmed = 0;

        foreach ($this->repository->byIds($message->resultIds) as $result) {
            if ($result->isAccepted() === false) {
                continue;
            }

            $photo = $result->keepOnlyWhatIsPublic();
            $trimmed++;

            if ($photo !== null) {
                $photos[] = $photo;
            }
        }

        if ($photos !== []) {
            $this->messageBus->dispatch(new DeleteUnofficialResultPhotos($photos), [new DispatchAfterCurrentBusStamp()]);
        }

        return $trimmed;
    }
}
