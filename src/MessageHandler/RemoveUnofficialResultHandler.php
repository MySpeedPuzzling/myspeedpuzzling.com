<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\UnofficialResultNotFound;
use SpeedPuzzling\Web\Message\DeleteUnofficialResultPhotos;
use SpeedPuzzling\Web\Message\RemoveUnofficialResult;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A host takes an unofficial result out (venue-parts.md §5): the row goes, its photo after the commit
 */
#[AsMessageHandler]
readonly final class RemoveUnofficialResultHandler
{
    public function __construct(
        private RoundUnofficialResultRepository $repository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws UnofficialResultNotFound
     */
    public function __invoke(RemoveUnofficialResult $message): void
    {
        $result = $this->repository->getOfRound($message->roundId, $message->resultId);

        if ($result->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new UnofficialResultNotFound();
        }

        $photo = $result->photoPath;
        $this->repository->delete($result);

        if ($photo !== null) {
            $this->messageBus->dispatch(new DeleteUnofficialResultPhotos([$photo]), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
