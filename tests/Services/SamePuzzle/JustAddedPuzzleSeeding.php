<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\SamePuzzle;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;

/**
 * PLAYER_REGULAR has just added a puzzle that PUZZLE_300 is: same brand and pieces, no barcode, another name. They have nothing on
 * the older one.
 */
trait JustAddedPuzzleSeeding
{
    private const string NEW_PUZZLE = '018d0003-0000-0000-0000-0000000009a1';
    private const string NEW_NAME = 'Zauberhafter Blumenpark';

    private function seedJustAddedPuzzle(Connection $database): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Puzzle(
            id: Uuid::fromString(self::NEW_PUZZLE),
            piecesCount: 300,
            name: self::NEW_NAME,
            approved: false,
            manufacturer: $entityManager->find(Manufacturer::class, ManufacturerFixture::MANUFACTURER_RAVENSBURGER),
            addedByUser: $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR),
            addedAt: TestClock::now()->modify('-10 minutes'),
        ));
        $entityManager->flush();
        $database->executeStatement("UPDATE puzzle SET added_at = added_at - INTERVAL '1 year' WHERE id = ?", [PuzzleFixture::PUZZLE_300]);
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE puzzle_id = ? AND player_id = ?', [PuzzleFixture::PUZZLE_300, PlayerFixture::PLAYER_REGULAR]);
    }
}
