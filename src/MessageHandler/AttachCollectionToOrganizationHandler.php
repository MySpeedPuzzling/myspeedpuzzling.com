<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Message\AttachCollectionToOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\OrganizationCollections\ClubLoanLock;
use SpeedPuzzling\Web\Services\OrganizationCollections\CollectionLibrarians;
use SpeedPuzzling\Web\Value\CollectionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/collections/organization-collections.md: only the holder, who is on the organization's team, gives a
 * collection of "My puzzles" to the organization (O1). The holder's open loans of its puzzles become the club's (O8),
 * listings stay theirs (O9), and it is nobody's default collection any more (O10).
 */
#[AsMessageHandler]
readonly final class AttachCollectionToOrganizationHandler
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private OrganizationRepository $organizationRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private CollectionAccess $collectionAccess,
        private CollectionLibrarians $collectionLibrarians,
        private IdLock $idLock,
        private ClubLoanLock $clubLoanLock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws OrganizationNotFound
     * @throws OrganizationCollectionNotPossible
     */
    public function __invoke(AttachCollectionToOrganization $message): void
    {
        $collection = $this->collectionRepository->get($message->collectionId);

        if ($collection->player->id->toString() !== strtolower($message->playerId)) {
            throw new CollectionNotFound();
        }

        // Nobody adds or removes while its puzzles change hands
        $this->idLock->lockUntilCommit(Uuid::fromString($message->collectionId));
        $this->collectionRepository->refresh($collection);

        if ($collection->organization !== null) {
            throw OrganizationCollectionNotPossible::alreadyAttached();
        }

        if ($collection->type !== CollectionType::Owned) {
            throw OrganizationCollectionNotPossible::notMyPuzzles();
        }

        $organization = $this->organizationRepository->get($message->organizationId);

        if ($this->collectionAccess->isTeamNow($organization->id->toString(), $message->playerId) === false) {
            throw OrganizationCollectionNotPossible::notOnTeam();
        }

        // Read before the collection stops being the holder's own: "the holder has it among other own puzzles"
        $moving = fn (): array => $this->getOrganizationCollectionLoans->movingOnAttach(
            $collection->id->toString(),
            $collection->player->id->toString(),
            $organization->id->toString(),
        );
        // The club may be lending the same puzzle out of another collection right now: then the holder keeps theirs
        $this->clubLoanLock->lockPuzzles($organization->id->toString(), array_map(
            fn (string $loanId): string => $this->lentPuzzleRepository->get($loanId)->puzzle->id->toString(),
            $moving(),
        ));

        foreach ($moving() as $loanId) {
            $this->lentPuzzleRepository->getNow($loanId)->becomeTheOrganizations($organization, $collection);
        }

        // Whoever looked after it before did so for another organization, or for this one's earlier decision (O23)
        $this->collectionLibrarians->dropAllOf($collection);

        $collection->attachTo($organization);
    }
}
