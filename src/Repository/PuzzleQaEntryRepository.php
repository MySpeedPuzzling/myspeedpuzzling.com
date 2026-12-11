<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;

readonly final class PuzzleQaEntryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PuzzleQaNotWritable
     */
    public function get(string $entryId): PuzzleQaEntry
    {
        if (Uuid::isValid($entryId) === false) {
            throw new PuzzleQaNotWritable();
        }

        return $this->entityManager->find(PuzzleQaEntry::class, $entryId) ?? throw new PuzzleQaNotWritable();
    }

    public function save(PuzzleQaEntry $entry): void
    {
        $this->entityManager->persist($entry);
    }

    public function delete(PuzzleQaEntry $entry): void
    {
        $this->entityManager->remove($entry);
    }
}
