<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OrganizationCollections;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;

/**
 * One writer at a time for what an organization has lent of a puzzle (organization-collections.md O7): lending, passing
 * on, returning and taking the collection out wait for each other and then read the loan again. Without it two people
 * lending the same puzzle meet at the unique index, and two returns write two `return` transfers.
 *
 * THE order of locks, so nobody waits crosswise: the collection (IdLock on its id) first, then the loans - several of them
 * always in one call, which sorts them. Held until the transaction ends; taking one again inside it costs nothing.
 */
readonly final class ClubLoanLock
{
    public function __construct(
        private IdLock $idLock,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     */
    public function lockPuzzles(string $organizationId, array $puzzleIds): void
    {
        $this->lock(array_map(static fn (string $puzzleId): UuidInterface => self::key($organizationId, $puzzleId), $puzzleIds));
    }

    /**
     * Players' own loans among them are left alone.
     *
     * @param list<LentPuzzle> $loans
     */
    public function lockLoans(array $loans): void
    {
        $keys = [];

        foreach ($loans as $loan) {
            if ($loan->organization !== null) {
                $keys[] = self::key($loan->organization->id->toString(), $loan->puzzle->id->toString());
            }
        }

        $this->lock($keys);
    }

    /**
     * @param list<UuidInterface> $keys
     */
    private function lock(array $keys): void
    {
        usort($keys, static fn (UuidInterface $a, UuidInterface $b): int => $a->compareTo($b));

        foreach ($keys as $key) {
            $this->idLock->lockUntilCommit($key);
        }
    }

    private static function key(string $organizationId, string $puzzleId): UuidInterface
    {
        return Uuid::uuid5(strtolower($organizationId), strtolower($puzzleId));
    }
}
