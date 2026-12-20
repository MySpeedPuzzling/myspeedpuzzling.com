<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\HandOverOrganizationCollection;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\OrganizationCollections\OrganizationCollectionHolders;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/collections/organization-collections.md O16: a team member makes another team member the holder.
 */
#[AsMessageHandler]
readonly final class HandOverOrganizationCollectionHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private CollectionAccess $collectionAccess,
        private OrganizationCollectionHolders $holders,
        private IdLock $idLock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     * @throws OrganizationCollectionNotPossible
     */
    public function __invoke(HandOverOrganizationCollection $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        $organization = $collection->organization;

        if ($organization === null) {
            throw OrganizationCollectionNotPossible::notAttached();
        }

        $organizationId = $organization->id->toString();

        if ($this->collectionAccess->isTeamNow($organizationId, $message->playerId) === false) {
            throw new CollectionNotFound();
        }

        if ($this->collectionAccess->isTeamNow($organizationId, $message->newHolderId) === false) {
            throw OrganizationCollectionNotPossible::notOnTeam();
        }

        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));

        $this->holders->handOver($collection, $this->playerRepository->get($message->newHolderId));
    }
}
