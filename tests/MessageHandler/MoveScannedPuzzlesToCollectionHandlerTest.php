<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\MoveScannedPuzzlesToCollection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Multiscan's Move: each puzzle leaves its own collection, the whole batch in one transaction.
 */
final class MoveScannedPuzzlesToCollectionHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testPuzzlesFromDifferentCollectionsMoveInOneBatch(): void
    {
        // PUZZLE_1000_03 is in "My Ravensburger Collection", PUZZLE_500_02 (also) in the system collection
        $this->messageBus->dispatch(new MoveScannedPuzzlesToCollection(
            playerId: PlayerFixture::PLAYER_WITH_STRIPE,
            sourceCollectionIds: [
                PuzzleFixture::PUZZLE_1000_03 => CollectionFixture::COLLECTION_PUBLIC,
                PuzzleFixture::PUZZLE_500_02 => null,
            ],
            targetCollectionId: CollectionFixture::COLLECTION_STRIPE_TREFL,
        ));

        self::assertSame([CollectionFixture::COLLECTION_STRIPE_TREFL], $this->collectionsOf(PuzzleFixture::PUZZLE_1000_03, [CollectionFixture::COLLECTION_PUBLIC, CollectionFixture::COLLECTION_STRIPE_TREFL]));
        self::assertContains(CollectionFixture::COLLECTION_STRIPE_TREFL, $this->collectionsOf(PuzzleFixture::PUZZLE_500_02, [CollectionFixture::COLLECTION_STRIPE_TREFL]));
        self::assertSame('0', $this->database->fetchOne(
            'SELECT count(*)::text FROM collection_item WHERE player_id = :p AND puzzle_id = :z AND collection_id IS NULL',
            ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'z' => PuzzleFixture::PUZZLE_500_02],
        ), 'it left the system collection');
    }

    public function testAForeignSourceRefusesTheWholeBatch(): void
    {
        // An HTTP exception of a handler arrives unwrapped (UnwrapHttpExceptionMiddleware)
        try {
            $this->messageBus->dispatch(new MoveScannedPuzzlesToCollection(
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                sourceCollectionIds: [
                    PuzzleFixture::PUZZLE_1000_03 => CollectionFixture::COLLECTION_PUBLIC,
                    PuzzleFixture::PUZZLE_500_02 => CollectionFixture::COLLECTION_PRIVATE,
                ],
                targetCollectionId: CollectionFixture::COLLECTION_STRIPE_TREFL,
            ));
            self::fail('a collection of somebody else must refuse the batch');
        } catch (CollectionNotFound) {
        }

        self::assertSame([CollectionFixture::COLLECTION_PUBLIC], $this->collectionsOf(PuzzleFixture::PUZZLE_1000_03, [CollectionFixture::COLLECTION_PUBLIC]), 'nothing moved');
    }

    /**
     * @param list<string> $among
     * @return list<string>
     */
    private function collectionsOf(string $puzzleId, array $among): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT collection_id::text FROM collection_item WHERE player_id = :p AND puzzle_id = :z AND collection_id IN (:among)',
            ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'z' => $puzzleId, 'among' => $among],
            ['among' => ArrayParameterType::STRING],
        );

        return $ids;
    }
}
