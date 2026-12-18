<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OrganizationCollections;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Who holds an organization's collection (docs/features/collections/organization-collections.md O15, O16): the hand-over
 * itself, and who takes over when the holder leaves the team or deletes their account - the collection stays the club's.
 */
readonly final class OrganizationCollectionHolders
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $database,
        private CopyPhotoRepository $copyPhotoRepository,
        private ListingPhotosGoing $listingPhotosGoing,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Another team member holds the collection from now on: the row, every item, the chosen people. What the former
     * holder kept on the items for themselves - own field values and photos of their copy - is deleted, it never reaches
     * the new holder (O16).
     */
    public function handOver(Collection $collection, Player $newHolder): void
    {
        $former = $collection->player;

        if ($former->id->equals($newHolder->id)) {
            return;
        }

        $photos = $this->copyPhotoRepository->ofCollection($collection);
        $paths = [];

        if ($photos !== []) {
            $this->listingPhotosGoing->copyPhotosGoing($photos);

            foreach ($photos as $photo) {
                $paths[] = $photo->path;
                $paths[] = $photo->thumbnailPath;
                $this->copyPhotoRepository->delete($photo);
            }
        }

        // The items are flushed first, so the bulk statements below see (and win over) nothing pending in the unit of work
        $this->entityManager->flush();

        $parameters = [
            'collectionId' => $collection->id->toString(),
            'former' => $former->id->toString(),
            'newHolder' => $newHolder->id->toString(),
        ];

        // A genuine bulk change: a club's collection holds hundreds of puzzles, all of them change hands at once.
        // Own field values are the former holder's private data (O16)
        $this->database->executeStatement('UPDATE collection_item SET custom_values = NULL WHERE collection_id = :collectionId AND custom_values IS NOT NULL', $parameters);
        // Who added: the former holder's own adds become "Added by" them, the new holder's own adds become theirs
        $this->database->executeStatement('UPDATE collection_item SET added_by_id = :former, added_by_someone_else = true WHERE collection_id = :collectionId AND added_by_id IS NULL AND added_by_someone_else = false', $parameters);
        $this->database->executeStatement('UPDATE collection_item SET added_by_id = NULL, added_by_someone_else = false WHERE collection_id = :collectionId AND added_by_id = :newHolder', $parameters);
        $this->database->executeStatement('UPDATE collection_item SET player_id = :newHolder WHERE collection_id = :collectionId', $parameters);
        // The chosen people follow the collection; the new holder is no longer one of them
        $this->database->executeStatement('DELETE FROM collection_viewer WHERE collection_id = :collectionId AND viewer_id = :newHolder', $parameters);
        $this->database->executeStatement('UPDATE collection_viewer SET owner_id = :newHolder WHERE collection_id = :collectionId', $parameters);

        $collection->handOverTo($newHolder);
        // Written now: an account deletion deletes the former holder's collections by a bulk statement right after
        $this->entityManager->flush();

        // Loaded items keep the old holder in memory - read them again when needed
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[CollectionItem::class] ?? [] as $item) {
            if ($item instanceof CollectionItem && $item->collection?->id->equals($collection->id) === true) {
                $this->entityManager->detach($item);
            }
        }

        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteCopyPhotoObjects($paths), [new DispatchAfterCurrentBusStamp()]);
        }
    }

    /**
     * The team changed (a maintainer removed, the creator's account gone): every collection of the organization whose
     * holder is no longer on the team goes to the next team member (O15). `$leaving` is a player on the way out who
     * still sits in the rows (account deletion). Nobody left = the collection stays where it is.
     */
    public function afterTeamChange(Organization $organization, null|Player $leaving = null): void
    {
        $team = $this->teamOf($organization, $leaving);

        foreach ($this->collectionsOf($organization) as $collection) {
            if (in_array($collection->player->id->toString(), $team, true)) {
                continue;
            }

            $next = $team[0] ?? null;

            $nextHolder = $next !== null ? $this->entityManager->find(Player::class, $next) : null;

            if ($nextHolder !== null) {
                $this->handOver($collection, $nextHolder);
            }
        }
    }

    /**
     * Before an account is deleted: the organizations' collections it holds go to somebody else on their team, so
     * the account's collections can be deleted without the club's (O15). With nobody else on the team it goes with the
     * account.
     */
    public function beforeAccountDeleted(Player $player): void
    {
        /** @var list<Collection> $held */
        $held = $this->entityManager->createQueryBuilder()
            ->select('collection')
            ->from(Collection::class, 'collection')
            ->where('collection.player = :player')
            ->andWhere('collection.organization IS NOT NULL')
            ->setParameter('player', $player->id->toString())
            ->getQuery()
            ->getResult();

        foreach ($held as $collection) {
            $organization = $collection->organization;
            assert($organization !== null);
            $next = $this->teamOf($organization, $player)[0] ?? null;

            $nextHolder = $next !== null ? $this->entityManager->find(Player::class, $next) : null;

            if ($nextHolder !== null) {
                $this->handOver($collection, $nextHolder);
            }
        }
    }

    /**
     * The team in the order it takes over: the creator first, then the maintainers by id (stable, so a replay picks
     * the same person).
     *
     * @return list<string>
     */
    private function teamOf(Organization $organization, null|Player $without): array
    {
        $team = [];

        if ($organization->addedByPlayer !== null) {
            $team[] = $organization->addedByPlayer->id->toString();
        }

        $maintainers = [];

        foreach ($organization->maintainers as $maintainer) {
            $maintainers[] = $maintainer->id->toString();
        }

        sort($maintainers);
        $team = array_values(array_unique([...$team, ...$maintainers]));

        if ($without !== null) {
            $team = array_values(array_filter($team, static fn (string $id): bool => $id !== $without->id->toString()));
        }

        return $team;
    }

    /**
     * @return list<Collection>
     */
    private function collectionsOf(Organization $organization): array
    {
        /** @var list<Collection> $collections */
        $collections = $this->entityManager->createQueryBuilder()
            ->select('collection')
            ->from(Collection::class, 'collection')
            ->where('collection.organization = :organization')
            ->setParameter('organization', $organization->id->toString())
            ->orderBy('collection.id')
            ->getQuery()
            ->getResult();

        return $collections;
    }
}
