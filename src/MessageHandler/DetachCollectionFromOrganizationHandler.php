<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\OrganizationCollections\ClubLoanLock;
use SpeedPuzzling\Web\Services\OrganizationCollections\CollectionLibrarians;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/collections/organization-collections.md: the team gives the collection back to its holder - their own
 * puzzles again. The club's open loans of puzzles that only this collection held go back with it (O8); refused while
 * the holder lends one of those puzzles personally too. One the holder borrowed from the club ends as returned: it is
 * their own puzzle at home again.
 */
#[AsMessageHandler]
readonly final class DetachCollectionFromOrganizationHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private CollectionAccess $collectionAccess,
        private CollectionLibrarians $collectionLibrarians,
        private IdLock $idLock,
        private ClubLoanLock $clubLoanLock,
        private ReturnLentPuzzleHandler $returnLentPuzzle,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws OrganizationCollectionNotPossible
     */
    public function __invoke(DetachCollectionFromOrganization $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);
        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));
        $this->collectionRepository->refresh($collection);
        $organization = $collection->organization;

        if ($organization === null) {
            throw OrganizationCollectionNotPossible::notAttached();
        }

        if ($this->collectionAccess->isTeamNow($organization->id->toString(), $message->playerId) === false) {
            throw new CollectionNotFound();
        }

        $collectionId = $collection->id->toString();
        $organizationId = $organization->id->toString();

        $holderId = $collection->player->id->toString();

        // One of these returned or passed on at this very moment: the lists below are read once that is done
        $this->clubLoanLock->lockLoans(array_map($this->lentPuzzleRepository->get(...), [
            ...$this->getOrganizationCollectionLoans->movingOnDetach($collectionId, $organizationId, $holderId),
            ...$this->getOrganizationCollectionLoans->endingOnDetach($collectionId, $organizationId, $holderId),
        ]));

        if ($this->getOrganizationCollectionLoans->blockingDetach($collectionId, $organizationId, $holderId) > 0) {
            throw OrganizationCollectionNotPossible::loansCanNotGoBack();
        }

        $ending = $this->getOrganizationCollectionLoans->endingOnDetach($collectionId, $organizationId, $holderId);

        foreach ($this->getOrganizationCollectionLoans->movingOnDetach($collectionId, $organizationId, $holderId) as $loanId) {
            $this->lentPuzzleRepository->getNow($loanId)->becomeThePlayers($collection->player);
        }

        foreach ($ending as $loanId) {
            ($this->returnLentPuzzle)(new ReturnLentPuzzle($loanId, $message->playerId));
        }

        // Librarians are the organization's: the keeper's own collection has none (O23)
        $this->collectionLibrarians->dropAllOf($collection);

        $collection->detach();
    }
}
