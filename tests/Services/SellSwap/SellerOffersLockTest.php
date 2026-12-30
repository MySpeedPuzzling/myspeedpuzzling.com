<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\SellSwap;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsOfferedInBox;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleToSellSwapList;
use SpeedPuzzling\Web\Message\AdminRemoveListing;
use SpeedPuzzling\Web\Message\AnswerListingRequest;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\BringListingToEvent;
use SpeedPuzzling\Web\Message\ChooseEventOffers;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EditSellSwapListItem;
use SpeedPuzzling\Web\Message\MarkListingAsReserved;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\MarkPuzzlesAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\OfferBox;
use SpeedPuzzling\Web\Message\RemoveListingReservation;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSellSwapList;
use SpeedPuzzling\Web\Message\RemovePuzzleListingReservations;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromSellSwapList;
use SpeedPuzzling\Web\Message\ReservePuzzleListings;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\WithdrawListingRequest;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\Progression\PlayerProgressionLock;
use SpeedPuzzling\Web\Services\PuzzleBoxes\MergedPuzzlesInOffers;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One writer of a seller's offers at a time. The test's own connection never commits, so a second session does not see the
 * offers - only the locks, and those are what is asked here: the order, who waits, and what is looked at after waiting.
 */
final class SellerOffersLockTest extends KernelTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    private Connection $database;
    private MessageBusInterface $messageBus;
    private Connection $otherSession;
    private string $seller;
    private string $first;
    private string $second;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->seller = $this->seedPlayer('Seller');
        $this->first = $this->seedPuzzle(500, 'First');
        $this->second = $this->seedPuzzle(500, 'Second');

        $databaseUrl = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($databaseUrl);
        $parameters = (new DsnParser(['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']))->parse($databaseUrl);
        // The database of this very connection: ParaTest's workers run on clones, and a lock is only seen in its own one
        $database = $this->database->fetchOne('SELECT current_database()');
        self::assertIsString($database);
        $this->otherSession = DriverManager::getConnection(['dbname' => $database] + $parameters);
    }

    protected function tearDown(): void
    {
        $this->otherSession->close();

        parent::tearDown();
    }

    /**
     * Two requests at the same moment: the second one waits, and then finds what the first one saved
     */
    public function testASecondOfferAtTheSameMomentWaitsForTheFirst(): void
    {
        $box = $this->seedBox([$this->first, $this->second], 2);
        $alone = new AddPuzzleToSellSwapList($this->seller, $this->second, ListingType::Sell, 5.0, PuzzleCondition::New, null);

        foreach (['the box' => $this->offerOf($box), 'one puzzle' => $alone] as $what => $message) {
            $this->otherSession->beginTransaction();
            (new SellerOffersLock($this->otherSession))->lock([$this->seller]);

            self::assertSame('55P03', $this->waits(fn () => $this->messageBus->dispatch($message)), "{$what}: waits for the other request");
            self::assertSame(0, $this->countOffers());

            // Another seller has nothing to do with it
            $this->messageBus->dispatch(new AddPuzzleToSellSwapList($this->seedPlayer('Another seller'), $this->first, ListingType::Sell, 5.0, PuzzleCondition::New, null));
            $this->otherSession->rollBack();
        }

        $this->messageBus->dispatch($this->offerOf($box));

        self::assertFalse((new SellerOffersLock($this->otherSession))->tryLock([$this->seller]), 'Held until the offer is committed');

        foreach ([$this->offerOf($box), $alone] as $message) {
            self::assertInstanceOf(PuzzleIsOfferedInBox::class, $this->refusalOf($message));
        }

        self::assertSame(1, $this->countOffers());
    }

    /**
     * Whoever waited has loaded the offer before (the controller did): sold twice otherwise
     */
    public function testAnOfferGoneOrChangedWhileWaitingIsReadAgain(): void
    {
        $offers = self::getContainer()->get(SellSwapListItemRepository::class);
        $gone = $this->seedListing($this->seller, $this->first);
        $reserved = $this->seedListing($this->seller, $this->second);
        $offers->get($gone);
        self::assertFalse($offers->get($reserved)->reserved);

        // Past Doctrine, like another request
        $this->database->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $gone]);
        $this->database->executeStatement('UPDATE sell_swap_list_item SET reserved = true WHERE id = :id', ['id' => $reserved]);

        self::assertInstanceOf(SellSwapListItemNotFound::class, $this->refusalOf(new MarkPuzzleAsSoldOrSwapped($gone, $this->seller, null)));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM sold_swapped_item WHERE seller_id = :seller', ['seller' => $this->seller]));
        self::assertTrue($offers->getAsStoredNow($reserved)->reserved);
    }

    public function testEveryWriterTakesTheLockOfTheSellerFirst(): void
    {
        $single = $this->seedListing($this->seller, $this->first);
        $nowhere = Uuid::uuid7()->toString();

        $messages = [
            $this->offerOf($nowhere),
            new AddPuzzleToSellSwapList($this->seller, $this->first, ListingType::Sell, 5.0, PuzzleCondition::New, null),
            new EditSellSwapListItem($single, $this->seller, ListingType::Sell, 5.0, PuzzleCondition::New, null),
            new MarkListingAsReserved($single, $this->seller),
            new RemoveListingReservation($single, $this->seller),
            new ReservePuzzleListings($this->seller, [$this->first]),
            new RemovePuzzleListingReservations($this->seller, [$this->first]),
            new ChooseEventOffers($this->seller, $nowhere, []),
            new BringListingToEvent($this->seller, $single, $nowhere, null),
            new AnswerListingRequest($nowhere, $this->seller, []),
            new MarkPuzzleAsSoldOrSwapped($nowhere, $this->seller, null),
            new MarkPuzzlesAsSoldOrSwapped($this->seller, []),
            new RemovePuzzleFromSellSwapList($this->seller, $this->first),
            new RemovePuzzlesFromSellSwapList($this->seller, []),
            new DeletePlayer($this->seller),
        ];

        foreach ($messages as $message) {
            $statements = $this->statementsOf($message);

            self::assertNotSame([], $statements, $message::class);
            self::assertTrue($this->isLockOf($this->seller, $statements[0]), $message::class . ' begins with ' . $statements[0]['sql']);
        }
    }

    /**
     * Somebody else acts on the seller's offers: whose they are is read without loading them, then comes the lock
     */
    public function testWhoeverActsTheLockIsTheSellers(): void
    {
        $single = $this->seedListing($this->seller, $this->first);
        $buyer = $this->seedPlayer('Buyer');
        $this->askFor($buyer, [$this->seller => [$single]]);
        $request = $this->requestIdOf($buyer, $this->seller);
        $item = $this->itemIdFor($request, $single);
        $this->answerRequest($request, $this->seller, [$item => 'yes']);

        foreach ([new WithdrawListingRequest($request, $buyer), new AdminRemoveListing($single, PlayerFixture::PLAYER_ADMIN)] as $message) {
            $statements = $this->statementsOf($message);
            $lock = array_find_key($statements, fn (array $statement): bool => $this->isLockOf($this->seller, $statement));

            self::assertNotNull($lock, $message::class);
            self::assertSame([], array_filter(
                array_slice($statements, 0, $lock),
                static fn (array $statement): bool => preg_match('/^\s*(?:INSERT|UPDATE|DELETE)/i', $statement['sql']) === 1 || preg_match('/^SELECT .*\bprice\b.* FROM sell_swap_list_item/i', $statement['sql']) === 1,
            ), $message::class . ' neither writes nor loads an offer before the lock');
        }
    }

    /**
     * A merge used to lock the puzzles alone: a seller holding their lock and waiting for the puzzle, the merge waiting for
     * the seller's offers. Now both begin with the sellers.
     */
    public function testAMergeAndItsRevertLockTheSellersBeforeThePuzzles(): void
    {
        $this->seedListing($this->seller, $this->first);
        $inBox = $this->seedPlayer('Seller of a box');
        $this->seedBoxOffer($inBox, [$this->seedPuzzle(500), $this->first]);
        $ofSurvivor = $this->seedPlayer('Seller of the other one');
        $this->seedListing($ofSurvivor, $this->second);
        $request = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($request, $this->second, PlayerFixture::PLAYER_REGULAR, [$this->first]));
        $merge = new ApprovePuzzleMergeRequest(
            mergeRequestId: $request,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $this->second,
            mergedName: 'Second',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
        );

        $this->otherSession->beginTransaction();
        (new SellerOffersLock($this->otherSession))->lock([$inBox]);
        self::assertSame('55P03', $this->waits(fn () => $this->messageBus->dispatch($merge)), 'Waits while one of the sellers writes');
        $this->otherSession->rollBack();

        foreach (['the merge' => $merge, 'the revert' => new RevertPuzzleMergeRequest($request, PlayerFixture::PLAYER_ADMIN, $this->second)] as $what => $message) {
            $statements = $this->statementsOf($message);
            $puzzles = array_find_key($statements, static fn (array $statement): bool => str_contains($statement['sql'], 'FROM puzzle ') && str_contains($statement['sql'], 'FOR UPDATE'));
            self::assertNotNull($puzzles, $what);

            foreach ([$this->seller, $inBox, $ofSurvivor] as $seller) {
                $lock = array_find_key($statements, fn (array $statement): bool => $this->isLockOf($seller, $statement));
                self::assertNotNull($lock, $what);
                self::assertLessThan($puzzles, $lock, $what);
            }
        }
    }

    /**
     * Holding the puzzles the merge must not wait for a seller who came in between: the moderator tries again
     */
    public function testASellerWhoCameMeanwhileIsNotWaitedFor(): void
    {
        $this->seedListing($this->seller, $this->first);
        $merged = self::getContainer()->get(MergedPuzzlesInOffers::class);
        $this->database->executeStatement("SET LOCAL lock_timeout = '1s'");

        $this->otherSession->beginTransaction();
        (new SellerOffersLock($this->otherSession))->lock([$this->seller]);

        try {
            $merged->assertNoOtherSeller([$this->first], []);
            self::fail('The merge goes on beside a seller who writes offers of its puzzles');
        } catch (PuzzleChangedMeanwhile) {
        }

        $merged->assertNoOtherSeller([$this->second], []);
        $this->otherSession->rollBack();
        $merged->assertNoOtherSeller([$this->first], []);

        self::assertFalse((new SellerOffersLock($this->otherSession))->tryLock([$this->seller]), 'Held from now on');
    }

    private function offerOf(string $box): OfferBox
    {
        return new OfferBox(Uuid::uuid7(), $this->seller, $box, ListingType::Sell, 40.0, PuzzleCondition::LikeNew, null);
    }

    private function countOffers(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $this->seller]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * The SQLSTATE a wait of more than half a second ends with - 55P03 = cut by lock_timeout. The test goes on as if
     * nothing had happened.
     */
    private function waits(callable $save): null|string
    {
        $this->database->executeStatement('SAVEPOINT before_waiting');
        $this->database->executeStatement("SET LOCAL lock_timeout = '500ms'");

        try {
            $save();
        } catch (\Throwable $exception) {
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof DriverException) {
                    return $cause->getSQLState();
                }
            }

            throw $exception;
        } finally {
            $this->database->executeStatement('ROLLBACK TO SAVEPOINT before_waiting');
        }

        return null;
    }

    private function refusalOf(object $message): null|\Throwable
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $refusal) {
            return $refusal;
        }

        return null;
    }

    /**
     * @return list<array{sql: string, params: array<mixed>}>
     */
    private function statementsOf(object $message): array
    {
        /** @var DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        // Refused or not: the lock comes first
        $this->refusalOf($message);

        /** @var list<array{sql: string, params: array<mixed>}> $statements */
        $statements = $holder->getData()['default'] ?? [];

        return array_values(array_filter(
            $statements,
            static fn (array $statement): bool => preg_match('/^"?(?:SAVEPOINT|RELEASE|ROLLBACK|START|BEGIN|COMMIT)\b/i', $statement['sql']) !== 1,
        ));
    }

    /**
     * @param array{sql: string, params: array<mixed>} $statement
     */
    private function isLockOf(string $seller, array $statement): bool
    {
        return str_contains($statement['sql'], 'pg_advisory_xact_lock')
            && in_array(SellerOffersLock::KEY_SPACE, $statement['params'], false)
            && in_array(PlayerProgressionLock::keyOf($seller), $statement['params'], false);
    }
}
