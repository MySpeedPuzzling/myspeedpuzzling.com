<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SellSwap;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Progression\PlayerProgressionLock;

/**
 * One writer of a seller's offers at a time (docs/features/multi-box/README.md "Who writes offers"). The database refuses
 * a second offer of one puzzle alone; it does not see a puzzle in two boxes, or alone and in a box. Every handler that
 * adds, changes or takes off offers takes this lock as its first statement and only then looks at them - two requests at
 * the same moment would both find nothing in the way otherwise.
 *
 * The order is always the same: the seller, then the puzzles, then the offers. Whoever holds a puzzle never waits for a
 * seller (tryLock()), so a puzzle merge and a seller can not wait for each other.
 *
 * The key is the owner of the offers, whoever acts (an admin, a buyer who takes a request back). Transaction-scoped: the
 * commit or rollback releases it, and taking it again in the same transaction is free. What was loaded before the lock
 * may be old by then: SellSwapListItemRepository::getAsStoredNow().
 */
readonly final class SellerOffersLock
{
    // Beside PlayerProgressionLock::KEY_SPACE
    public const int KEY_SPACE = 0x58500002;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Several sellers in the order of their keys, so two merges never wait for each other in a circle.
     *
     * @param list<string> $sellerIds
     */
    public function lock(array $sellerIds): void
    {
        foreach (self::keysOf($sellerIds) as $key) {
            $this->database->executeQuery(
                'SELECT pg_advisory_xact_lock(CAST(:keySpace AS INTEGER), CAST(:key AS INTEGER))',
                ['keySpace' => self::KEY_SPACE, 'key' => $key],
            );
        }
    }

    /**
     * Without waiting, for whoever holds puzzles already. False = somebody writes offers of one of them right now.
     *
     * @param list<string> $sellerIds
     */
    public function tryLock(array $sellerIds): bool
    {
        foreach (self::keysOf($sellerIds) as $key) {
            $locked = $this->database->fetchOne(
                'SELECT pg_try_advisory_xact_lock(CAST(:keySpace AS INTEGER), CAST(:key AS INTEGER))',
                ['keySpace' => self::KEY_SPACE, 'key' => $key],
            );

            if ($locked !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * The puzzles of a new offer, after lock(): waits until a merge of one of them is over, and none begins before the
     * offer is saved. The same lock the foreign key takes at the insert, only before the look at the other offers and in
     * the order a merge locks puzzles.
     *
     * @param list<string> $puzzleIds
     */
    public function holdPuzzles(array $puzzleIds): void
    {
        $this->database->executeQuery(
            'SELECT id FROM puzzle WHERE id IN (:puzzleIds) ORDER BY id FOR KEY SHARE',
            ['puzzleIds' => array_values(array_filter($puzzleIds, Uuid::isValid(...)))],
            ['puzzleIds' => ArrayParameterType::STRING],
        );
    }

    /**
     * The same for everything the catalogue has in a box, secret or not
     */
    public function holdPuzzlesOfBox(string $boxId): void
    {
        $this->database->executeQuery(
            'SELECT id FROM puzzle WHERE id IN (SELECT puzzle_id FROM puzzle_box_item WHERE puzzle_box_id = :boxId) ORDER BY id FOR KEY SHARE',
            ['boxId' => $boxId],
        );
    }

    /**
     * @param list<string> $sellerIds
     * @return list<int>
     */
    private static function keysOf(array $sellerIds): array
    {
        $keys = array_values(array_unique(array_map(PlayerProgressionLock::keyOf(...), $sellerIds)));
        sort($keys);

        return $keys;
    }
}
