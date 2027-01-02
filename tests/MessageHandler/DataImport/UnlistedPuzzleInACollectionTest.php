<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Message\DeleteCollection;
use SpeedPuzzling\Web\Message\SuggestUnlistedPuzzlePairings;
use SpeedPuzzling\Web\Query\GetImportPhotos;
use SpeedPuzzling\Web\Query\GetUnlistedPuzzles;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedKeptReason;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleStillThere;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A puzzle only its player sees, put by hand into one of their collections (docs/features/data-import/unlisted-puzzles.md "In
 * a collection"): a mark that names the collection, never an item of it - until the puzzle is matched.
 */
final class UnlistedPuzzleInACollectionTest extends KernelTestCase
{
    use UnlistedScenario;

    private Connection $database;
    private null|UnlistedPuzzleAdded $added = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testItIsInTheOneCollectionThePlayerChoseLastAndNeverAnItemOfIt(): void
    {
        $player = $this->seedPairingPlayer('in-collection');
        $shelf = $this->collection($player, 'Zq Shelf');
        $before = $this->publicCounts();
        $id = $this->put($player, 'Zq Private Pier', new UnlistedCollectionPlace(null, '  From my aunt '), ['4005556000001'], ['Zq-17']);

        self::assertSame(['Zq Private Pier'], $this->namesIn($player, null));
        self::assertSame([], $this->namesIn($player, $shelf));
        self::assertSame([['in_collection', 'From my aunt', null, null]], $this->marks($id));
        self::assertSame(['["4005556000001"]', '["Zq-17"]'], $this->database->fetchNumeric('SELECT eans::jsonb::text, brand_codes::jsonb::text FROM unlisted_puzzle WHERE id = :id', ['id' => $id]));

        // The same puzzle again, into another collection: it moves, says what it knew before and learns the new code
        self::assertNull($this->added?->movedFrom);
        self::assertSame($id, $this->put($player, 'Zq Private Pier', new UnlistedCollectionPlace($shelf), ['4005556000002']));
        // ... and the answer names the collection it left (null = the main one), so that the player can be told
        self::assertEquals(new UnlistedCollectionPlace(null), $this->added?->movedFrom);
        self::assertSame([], $this->namesIn($player, null));
        self::assertSame(['Zq Private Pier'], $this->namesIn($player, $shelf));
        self::assertSame([['in_collection', 'From my aunt', null, $shelf]], $this->marks($id));
        self::assertSame('["4005556000001", "4005556000002"]', $this->database->fetchOne('SELECT eans::jsonb::text FROM unlisted_puzzle WHERE id = :id', ['id' => $id]));

        self::assertSame($before, $this->publicCounts());
        // Asked for with somebody else's id: nothing
        self::assertSame([], $this->namesIn($this->seedPairingPlayer('in-collection-other'), $shelf));
    }

    /**
     * Back after saving, then another collection or another puzzle in the same form: what the player is told is what is there
     */
    public function testTheFormSentAgainPutsThePuzzleWhereItSaysNow(): void
    {
        $player = $this->seedPairingPlayer('sent-again');
        $shelf = $this->collection($player, 'Zq Second Thought');
        $formId = Uuid::uuid7();
        $id = $this->put($player, 'Zq Sent Again', new UnlistedCollectionPlace(null), formId: $formId);
        self::assertSame($formId->toString(), $id);

        $this->put($player, 'Zq Sent Again', new UnlistedCollectionPlace(null), formId: $formId);
        self::assertEquals(new UnlistedPuzzleAdded($id, alreadyThere: false), $this->added);

        $this->put($player, 'Zq Sent Again', new UnlistedCollectionPlace($shelf), formId: $formId);
        self::assertEquals(new UnlistedPuzzleAdded($id, alreadyThere: false, movedFrom: new UnlistedCollectionPlace(null)), $this->added);
        self::assertSame(['Zq Sent Again'], $this->namesIn($player, $shelf));

        // Another name is another puzzle, nothing is overwritten - and the first one is named: it may be the typing mistake
        self::assertNotSame($id, $this->put($player, 'Zq Another One', new UnlistedCollectionPlace($shelf), formId: $formId));
        self::assertEquals(new UnlistedPuzzleStillThere($id, 'Zq Sent Again'), $this->added?->stillThere);
        self::assertEqualsCanonicalizing(['Zq Sent Again', 'Zq Another One'], $this->namesIn($player, $shelf));

        // Not beside it: nothing to say
        $this->put($player, 'Zq Elsewhere', new UnlistedCollectionPlace(null), formId: $formId);
        self::assertNull($this->added?->stillThere);
    }

    public function testOneThatIsMatchedAlreadyIsPutNowhere(): void
    {
        $player = $this->seedPairingPlayer('matched-before');
        $catalogueId = $this->seedCataloguePuzzle('Zq Matched Before', 500, $this->seedBrand('Zqbefore'));
        $id = $this->put($player, 'Zq Matched Before', null);
        $this->pairUnlisted($player, $id, $catalogueId);

        $this->put($player, 'Zq Matched Before', new UnlistedCollectionPlace(null));
        self::assertEquals(new UnlistedPuzzleAdded($id, alreadyThere: true, matchedBefore: true, matchedPuzzleId: $catalogueId), $this->added);
        self::assertSame([], $this->marks($id));
        self::assertSame([], $this->items($player));
    }

    /**
     * "I own it" of a file, matched before the player types the same puzzle into the add form: a new mark would stand in the
     * collection's box as "unlisted" for ever, as no matching comes any more to make an item of it
     */
    public function testAMatchedOneOfAFileGetsNoSecondMarkUntilThePlayerTakesTheMatchingBack(): void
    {
        $player = $this->seedPairingPlayer('matched-file');
        [$import, $sheet] = $this->importOf($player);
        $rowId = $this->ownedRow($import, $sheet, 'Zq File Fjord', 500, 'Zqfjord');
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq File Fjord');
        $this->addAndWork($import, $player);
        $id = $this->database->fetchOne('SELECT id FROM unlisted_puzzle WHERE player_id = :id', ['id' => $player->id->toString()]);
        self::assertIsString($id);
        $catalogueId = $this->seedCataloguePuzzle('Zq File Fjord', 500, $this->seedBrand('Zqfjord'));
        $pairingId = (string) $this->pairUnlisted($player, $id, $catalogueId)->pairingId;
        $shelf = $this->collection($player, 'Zq File Shelf');

        foreach ([$shelf, null] as $collectionId) {
            self::assertSame($id, $this->put($player, 'Zq File Fjord', new UnlistedCollectionPlace($collectionId), brand: 'Zqfjord'));
            self::assertEquals(new UnlistedPuzzleAdded($id, alreadyThere: true, matchedBefore: true, matchedPuzzleId: $catalogueId), $this->added);
            self::assertSame([['owned', $rowId, null]], $this->marksWithTheirRows($id));
            self::assertSame([], $this->namesIn($player, $collectionId));
        }

        self::assertSame([[null, null]], $this->items($player));

        // Taken back: it lies nowhere it was not put, and now it can be put there
        $this->undoPairing($player, $pairingId);
        self::assertSame([['owned', $rowId, null]], $this->marksWithTheirRows($id));
        self::assertSame([], $this->items($player));
        self::assertSame([], $this->namesIn($player, $shelf));

        $this->put($player, 'Zq File Fjord', new UnlistedCollectionPlace($shelf), brand: 'Zqfjord');
        self::assertFalse($this->added?->matchedBefore);
        self::assertSame(['Zq File Fjord'], $this->namesIn($player, $shelf));
    }

    /**
     * What the add form promises under the field ("With it we can find the puzzle in the puzzle database later.")
     */
    public function testItsBarcodeFindsItInTheDatabaseLaterUnderAnyName(): void
    {
        $player = $this->seedPairingPlayer('barcode-later');
        $id = $this->put($player, 'Zq Boats of Grandmother', new UnlistedCollectionPlace(null), ['4005556000019']);
        $catalogue = $this->seedCataloguePuzzle('Zq Regatta at Noon', 500, eans: ['4005556000019']);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SuggestUnlistedPuzzlePairings());

        self::assertSame([$catalogue, null], $this->database->fetchNumeric('SELECT suggested_puzzle_id, paired_puzzle_id FROM unlisted_puzzle WHERE id = :id', ['id' => $id]));
    }

    public function testACollectionOfSomebodyElseOrOfAnOrganizationIsRefusedAndNothingIsWritten(): void
    {
        $player = $this->seedPairingPlayer('refused');
        $foreign = $this->collection($this->seedPairingPlayer('refused-other'), 'Zq Foreign');
        $clubs = $this->collection($player, 'Zq Club');
        $organization = new Organization(Uuid::uuid7(), 'Zq Test Club', 'zq-test-club-' . Uuid::uuid7()->toString(), TestClock::now());
        $this->pairingEntityManager()->persist($organization);
        $this->pairingEntityManager()->find(Collection::class, $clubs)?->attachTo($organization);
        $this->pairingEntityManager()->flush();

        foreach ([$foreign, $clubs, Uuid::uuid7()->toString()] as $collectionId) {
            try {
                $this->put($player, 'Zq Refused Reef', new UnlistedCollectionPlace($collectionId));
                $refused = false;
            } catch (CollectionNotFound) {
                $refused = true;
            }

            self::assertTrue($refused, 'Put into ' . $collectionId);
        }

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :id', ['id' => $player->id->toString()]));
    }

    public function testADeletedCollectionLeavesThePuzzleOnTheList(): void
    {
        $player = $this->seedPairingPlayer('deleted-shelf');
        $shelf = $this->collection($player, 'Zq Gone');
        $id = $this->put($player, 'Zq Lasting Lake', new UnlistedCollectionPlace($shelf));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteCollection($shelf, $player->id->toString()));

        self::assertSame([], $this->marks($id));
        self::assertSame(['Zq Lasting Lake'], array_column(self::getContainer()->get(GetUnlistedPuzzles::class)->page($player->id->toString(), 10, 0), 'name'));
    }

    /**
     * The same puzzle from a file ("I own it") and by hand in a collection: two marks. The deleted collection takes its own
     */
    public function testADeletedCollectionLeavesWhatTheFileSaid(): void
    {
        $player = $this->seedPairingPlayer('two-marks');
        [, $rowId, $id, $shelf] = $this->ownedInAFileAndByHand($player, 'Zq Both Bay');
        self::assertSame([['in_collection', null, $shelf], ['owned', $rowId, null]], $this->marksWithTheirRows($id));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteCollection($shelf, $player->id->toString()));

        self::assertSame([['owned', $rowId, null]], $this->marksWithTheirRows($id));
        self::assertSame(['Zq Both Bay' => true], array_column(self::getContainer()->get(GetUnlistedPuzzles::class)->page($player->id->toString(), 10, 0), 'owned', 'name'));
    }

    /**
     * A mark made by hand names no row (`import_row_id` is null): what asks about the rows of an import neither takes it for
     * one of them nor loses one of them beside it
     */
    public function testAnImportAnswersForItsOwnMarkOnly(): void
    {
        $player = $this->seedPairingPlayer('import-beside');
        $photo = 'https://firebasestorage.googleapis.com/v0/b/puzzletracker-96482.appspot.com/o/user%2Fzq%2Fimage%2Fzq.jpg?alt=media';
        [$import, $rowId, $id, $shelf] = $this->ownedInAFileAndByHand($player, 'Zq Beside Beach', ['pictureUrl' => $photo]);
        $importId = $import->id->toString();
        $rows = self::getContainer()->get(DataImportRowRepository::class);
        $photos = self::getContainer()->get(GetImportPhotos::class);
        $reader = self::getContainer()->get(GetUnlistedPuzzles::class);

        // Not matched: the row's photo waits once, not once for every mark; nothing of the import became real
        self::assertSame(1, $photos->ofImport($importId, $player->id->toString())->forMatch);
        self::assertSame([], $reader->matchedImportRows($player->id->toString(), [$rowId]));

        // Matched: the photo's place is the item of the row, not the one the player put on the shelf
        $catalogueId = $this->seedCataloguePuzzle('Zq Beside Beach', 500, $this->seedBrand('Zqbeside'));
        $pairingId = (string) $this->pairUnlisted($player, $id, $catalogueId)->pairingId;
        self::assertCount(2, $this->items($player));
        self::assertSame([$rowId], $reader->matchedImportRows($player->id->toString(), [$rowId]));
        self::assertSame(
            $this->database->fetchOne('SELECT id FROM collection_item WHERE player_id = :id AND collection_id IS NULL', ['id' => $player->id->toString()]),
            $rows->nextPhotoToBring($importId)['collectionItemId'] ?? null,
        );
        $this->undoPairing($player, $pairingId);

        // The import taken back: its own mark goes, the one made by hand and the puzzle stay
        $this->undo($import, $player, DataImportUndoScope::Import);
        self::assertSame([['in_collection', null, $shelf]], $this->marksWithTheirRows($id));
        self::assertSame(['Zq Beside Beach'], $this->namesIn($player, $shelf));
    }

    /**
     * "You own it" on "Unlisted puzzles" says the same as the collection does
     */
    public function testOnlyACollectionOfOnesOwnPuzzlesSaysYouOwnIt(): void
    {
        $player = $this->seedPairingPlayer('own-it');
        $this->put($player, 'Zq A Main', new UnlistedCollectionPlace(null));
        $this->put($player, 'Zq B Shelf', new UnlistedCollectionPlace($this->collection($player, 'Zq Mine')));
        $this->put($player, 'Zq C Wishes', new UnlistedCollectionPlace($this->collection($player, 'Zq Wishes', CollectionType::Wishlist)));
        $this->put($player, 'Zq D Nowhere', null);

        self::assertSame(
            ['Zq A Main' => true, 'Zq B Shelf' => true, 'Zq C Wishes' => false, 'Zq D Nowhere' => false],
            array_column(self::getContainer()->get(GetUnlistedPuzzles::class)->page($player->id->toString(), 10, 0), 'owned', 'name'),
        );
    }

    /**
     * @return iterable<string, array{null|CollectionType, bool}> null: the main collection; whether the puzzle is at home then
     */
    public static function collections(): iterable
    {
        yield 'the main collection' => [null, true];
        yield 'an own collection' => [CollectionType::Owned, true];
        yield 'a wish list of their own' => [CollectionType::Wishlist, false];
    }

    #[DataProvider('collections')]
    public function testMatchedItIsAnItemOfThatCollectionAndUndoTakesItOut(null|CollectionType $type, bool $atHome): void
    {
        $player = $this->seedPairingPlayer('match-in');
        $collection = $type === null ? null : $this->collection($player, 'Zq Match Shelf', $type);
        $catalogueId = $this->seedCataloguePuzzle('Zq Match Moor', 500, $this->seedBrand('Zqmoor'));
        $this->wish($player, $catalogueId);
        $id = $this->put($player, 'Zq Match Moor', new UnlistedCollectionPlace($collection, 'Without its box'));

        $pairingId = (string) $this->pairUnlisted($player, $id, $catalogueId)->pairingId;

        self::assertSame([[$collection, 'Without its box']], $this->items($player));
        self::assertSame([], $this->namesIn($player, $collection));
        self::assertSame($atHome ? 0 : 1, $this->wishes($player), 'Only a puzzle that is at home is no wish any more');

        $this->undoPairing($player, $pairingId);
        self::assertSame([], $this->items($player));
        self::assertSame(['Zq Match Moor'], $this->namesIn($player, $collection));
        self::assertSame(1, $this->wishes($player));
    }

    public function testAnItemThePlayerMovedSinceStaysWhereTheyPutIt(): void
    {
        $player = $this->seedPairingPlayer('moved-since');
        $shelf = $this->collection($player, 'Zq First Shelf');
        $catalogueId = $this->seedCataloguePuzzle('Zq Moving Mill', 500, $this->seedBrand('Zqmill'));
        $id = $this->put($player, 'Zq Moving Mill', new UnlistedCollectionPlace($shelf));
        $pairingId = (string) $this->pairUnlisted($player, $id, $catalogueId)->pairingId;

        $item = $this->pairingEntityManager()->getRepository(CollectionItem::class)->findOneBy(['player' => $player->id->toString()]);
        self::assertNotNull($item);
        $item->moveTo(null, TestClock::now());
        $this->pairingEntityManager()->flush();

        $this->undoPairing($player, $pairingId);
        self::assertSame([[null, null]], $this->items($player));
        self::assertSame(UnlistedKeptReason::MovedSince->value, $this->unlistedMarks($id)[0]['kept_reason']);
    }

    /**
     * Given to a club between the two: the club's list gets nothing of the player's, their main collection does
     */
    public function testACollectionThatIsAnOrganizationsByNowGetsNothing(): void
    {
        $player = $this->seedPairingPlayer('club-since');
        $shelf = $this->collection($player, 'Zq Given Away');
        $catalogueId = $this->seedCataloguePuzzle('Zq Given Garden', 500, $this->seedBrand('Zqgarden'));
        $id = $this->put($player, 'Zq Given Garden', new UnlistedCollectionPlace($shelf));
        $organization = new Organization(Uuid::uuid7(), 'Zq Given Club', 'zq-given-club-' . Uuid::uuid7()->toString(), TestClock::now());
        $this->pairingEntityManager()->persist($organization);
        $this->pairingEntityManager()->find(Collection::class, $shelf)?->attachTo($organization);
        $this->pairingEntityManager()->flush();

        $this->pairUnlisted($player, $id, $catalogueId);

        self::assertSame([[null, null]], $this->items($player));
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array{DataImport, string, string, string} the import, its row, the unlisted puzzle, the collection
     */
    private function ownedInAFileAndByHand(Player $player, string $name, array $more = []): array
    {
        [$import, $sheet] = $this->importOf($player);
        $rowId = $this->ownedRow($import, $sheet, $name, 500, 'Zqtwice', $more);
        $this->pair($import);
        $this->keepUnlisted($import, $player, $name);
        $this->addAndWork($import, $player);
        $shelf = $this->collection($player, 'Zq Second Shelf');
        $id = $this->put($player, $name, new UnlistedCollectionPlace($shelf), brand: 'Zqtwice');
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :id', ['id' => $player->id->toString()]));

        return [$import, $rowId, $id, $shelf];
    }

    /**
     * @return list<list<mixed>>
     */
    private function marksWithTheirRows(string $unlistedPuzzleId): array
    {
        return $this->database->fetchAllNumeric('SELECT kind, import_row_id, collection_id FROM unlisted_ownership WHERE unlisted_puzzle_id = :id ORDER BY kind', ['id' => $unlistedPuzzleId]);
    }

    /**
     * @param list<string> $eans
     * @param list<string> $brandCodes
     */
    private function put(Player $player, string $name, null|UnlistedCollectionPlace $place, array $eans = [], array $brandCodes = [], null|string $brand = null, null|UuidInterface $formId = null): string
    {
        $added = self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddUnlistedPuzzle(
            $formId ?? Uuid::uuid7(),
            $player->id->toString(),
            $name,
            500,
            $brand,
            eans: $eans,
            brandCodes: $brandCodes,
            place: $place,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(UnlistedPuzzleAdded::class, $added);
        $this->added = $added;
        $this->pairingEntityManager()->clear();
        $id = $this->database->fetchOne('SELECT id FROM unlisted_puzzle WHERE player_id = :player AND name = :name', ['player' => $player->id->toString(), 'name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    private function collection(Player $player, string $name, CollectionType $type = CollectionType::Owned): string
    {
        $owner = $this->pairingEntityManager()->find(Player::class, $player->id);
        self::assertNotNull($owner);
        $collection = new Collection(Uuid::uuid7(), $owner, $name, null, CollectionVisibility::Public, TestClock::now(), $type);
        $this->pairingEntityManager()->persist($collection);
        $this->pairingEntityManager()->flush();

        return $collection->id->toString();
    }

    private function wish(Player $player, string $puzzleId): void
    {
        $entityManager = $this->pairingEntityManager();
        $owner = $entityManager->find(Player::class, $player->id);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($owner);
        self::assertNotNull($puzzle);
        $entityManager->persist(new WishListItem(Uuid::uuid7(), $owner, $puzzle, true, TestClock::now()));
        $entityManager->flush();
    }

    /**
     * @return list<string>
     */
    private function namesIn(Player $player, null|string $collectionId): array
    {
        return array_column(self::getContainer()->get(GetUnlistedPuzzles::class)->inCollection($player->id->toString(), $collectionId, 10)['puzzles'], 'name');
    }

    /**
     * @return list<list<mixed>>
     */
    private function marks(string $unlistedPuzzleId): array
    {
        return $this->database->fetchAllNumeric('SELECT kind, comment, import_row_id, collection_id FROM unlisted_ownership WHERE unlisted_puzzle_id = :id', ['id' => $unlistedPuzzleId]);
    }

    /**
     * @return list<list<mixed>>
     */
    private function items(Player $player): array
    {
        return $this->database->fetchAllNumeric('SELECT collection_id, comment FROM collection_item WHERE player_id = :id', ['id' => $player->id->toString()]);
    }

    private function wishes(Player $player): mixed
    {
        return $this->database->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :id', ['id' => $player->id->toString()]);
    }
}
