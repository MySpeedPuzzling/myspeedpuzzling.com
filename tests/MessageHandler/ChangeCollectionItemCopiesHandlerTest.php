<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidCopies;
use SpeedPuzzling\Web\Message\ChangeCollectionItemCopies;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The number of copies of a collection item from the "Your copy" sheet (docs/features/collections/home-collection/
 * README.md "Your copy", D4): the owner's own item only, 1 to 99, nothing changed by a refusal.
 *
 * ITEM_01: PLAYER_WITH_STRIPE's 500_01 in their public collection.
 */
final class ChangeCollectionItemCopiesHandlerTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ITEM = CollectionItemFixture::ITEM_01;

    public function testTheOwnerSetsOneToNinetyNine(): void
    {
        self::bootKernel();

        foreach ([3, 99, 1] as $copies) {
            $this->dispatch(new ChangeCollectionItemCopies(self::ITEM, self::OWNER, $copies));
            self::assertSame($copies, $this->stored());
        }
    }

    public function testZeroAndAHundredAreRefusedAndNothingChanges(): void
    {
        self::bootKernel();
        $this->dispatch(new ChangeCollectionItemCopies(self::ITEM, self::OWNER, 4));

        foreach ([0, -1, 100] as $refused) {
            try {
                $this->dispatch(new ChangeCollectionItemCopies(self::ITEM, self::OWNER, $refused));
                self::fail(sprintf('%d copies are refused', $refused));
            } catch (InvalidCopies) {
                // UnwrapHttpExceptionMiddleware hands the 422 itself to the caller
            }

            self::assertSame(4, $this->stored());
        }
    }

    public function testSomebodyElsesItemIsNotThere(): void
    {
        self::bootKernel();

        try {
            $this->dispatch(new ChangeCollectionItemCopies(self::ITEM, PlayerFixture::PLAYER_REGULAR, 5));
            self::fail('Another player\'s item is not theirs to change');
        } catch (CollectionItemNotFound) {
            // The 404 itself, unwrapped like every exception carrying an HTTP status
        }

        self::assertSame(1, $this->stored());
    }

    private function dispatch(ChangeCollectionItemCopies $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function stored(): int
    {
        $copies = self::getContainer()->get(Connection::class)->fetchOne('SELECT copies FROM collection_item WHERE id = :id', ['id' => self::ITEM]);
        self::assertIsInt($copies);

        return $copies;
    }
}
