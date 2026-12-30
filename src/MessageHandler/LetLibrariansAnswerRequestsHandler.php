<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Message\LetLibrariansAnswerRequests;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/collections/organization-collections.md O30: only the team decides it, never a librarian.
 */
#[AsMessageHandler]
readonly final class LetLibrariansAnswerRequestsHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private CollectionAccess $collectionAccess,
        private IdLock $idLock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws OrganizationCollectionNotPossible
     */
    public function __invoke(LetLibrariansAnswerRequests $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        // Taken out of the organization at this very moment: it must not come out switched on
        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));
        $this->collectionRepository->refresh($collection);

        if ($collection->organization === null) {
            throw OrganizationCollectionNotPossible::notAttached();
        }

        if ($this->collectionAccess->isTeamNow($collection->organization->id->toString(), $message->playerId) === false) {
            throw new CollectionNotFound();
        }

        $collection->letLibrariansAnswerRequests($message->answer);
    }
}
