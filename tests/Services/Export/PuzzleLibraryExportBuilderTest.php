<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Export;

use DateTimeImmutable;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Message\MarkListingAsReserved;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\Export\ExportDocument;
use SpeedPuzzling\Web\Results\Export\ExportSection;
use SpeedPuzzling\Web\Services\Export\PuzzleLibraryExportBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class PuzzleLibraryExportBuilderTest extends KernelTestCase
{
    use BoxOfferSeeding;

    public function testEverySectionIsThereInOrderAndEveryRowHasEveryColumn(): void
    {
        $document = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame(
            ['collections', 'collection_items', 'wishlist', 'lent_out', 'borrowed', 'lend_borrow_history', 'sell_swap', 'sell_swap_events', 'sold_swapped', 'previously_owned', 'event_photos', 'event_puzzles', 'reactions', 'comments', 'puzzle_qa', 'puzzle_qa_helpful', 'hidden_results'],
            array_map(static fn (ExportSection $section): string => $section->name, $document->sections),
        );

        foreach ($document->sections as $section) {
            foreach ($section->rows as $row) {
                self::assertSame($section->columns, array_keys($row), sprintf('Section %s', $section->name));
            }
        }

        self::assertSame(PuzzleLibraryExportBuilder::FORMAT_VERSION, $document->about['format_version']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $document->about['player_id']);
        self::assertSame('GBP', $document->about['sell_swap_currency']);
    }

    /**
     * docs/features/collections/types-and-look.md: what a collection is for and how it looks, and when an item was done
     */
    public function testCollectionsCarryTheirTypeAndLookAndItemsWhenTheyWereDone(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->update('collection', ['type' => 'to_do', 'icon' => 'moon'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $database->executeStatement("UPDATE collection_item SET done_at = '2026-01-05 10:00:00' WHERE id = (SELECT id FROM collection_item WHERE collection_id = :id ORDER BY id LIMIT 1)", ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);

        $document = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);
        $byId = array_column($this->section($document, 'collections')->rows, null, 'collection_id');
        $look = static fn (array $row): array => [$row['type'], $row['icon'], $row['color']];
        // The colour it shows: the type's own, nothing was picked
        self::assertSame(['to_do', 'moon', 'indigo'], $look($byId[CollectionFixture::COLLECTION_STRIPE_TREFL]));
        self::assertSame(['owned', 'collection', 'coral'], $look($byId[Collection::SYSTEM_ID]));
        self::assertCount(1, array_filter(array_column($this->section($document, 'collection_items')->rows, 'done_at')));
    }

    public function testCollectionsStartWithTheSystemCollectionAndCountTheirItems(): void
    {
        $document = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);
        $collections = $this->section($document, 'collections')->rows;

        self::assertSame(Collection::SYSTEM_ID, $collections[0]['collection_id']);
        self::assertTrue($collections[0]['is_system_collection']);

        // Item counts match what the collection pages count
        $countItems = self::getContainer()->get(GetCollectionItems::class);
        $byId = array_column($collections, 'item_count', 'collection_id');
        self::assertCount(3, $byId);
        foreach ($byId as $collectionId => $itemCount) {
            $expected = $countItems->countByCollectionAndPlayer(
                $collectionId === Collection::SYSTEM_ID ? null : (string) $collectionId,
                PlayerFixture::PLAYER_WITH_STRIPE,
            );
            self::assertSame($expected, $itemCount, sprintf('Collection %s', $collectionId));
        }

        $items = $this->section($document, 'collection_items')->rows;
        self::assertCount(array_sum($byId), $items);

        // PUZZLE_500_02 is in the system collection and both custom ones - a row for each
        $inCollections = array_column(
            array_filter($items, static fn (array $row): bool => $row['puzzle_id'] === PuzzleFixture::PUZZLE_500_02),
            'collection_id',
        );
        sort($inCollections);
        $expected = [Collection::SYSTEM_ID, CollectionFixture::COLLECTION_PUBLIC, CollectionFixture::COLLECTION_STRIPE_TREFL];
        sort($expected);
        self::assertSame($expected, $inCollections);
    }

    public function testEveryItemSaysHowManyCopiesThePlayerKeepsThere(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE collection_item SET copies = 2 WHERE id = :id', ['id' => CollectionItemFixture::ITEM_01]);

        $section = $this->section($this->build(PlayerFixture::PLAYER_WITH_STRIPE), 'collection_items');

        // A new column right after the item's own ones, before the shared puzzle columns
        self::assertSame(['collection_item_id', 'collection_id', 'collection_name', 'added_at', 'comment', 'copies', 'photos'], array_slice($section->columns, 0, 7));
        $copies = array_column($section->rows, 'copies', 'collection_item_id');
        self::assertSame(2, $copies[CollectionItemFixture::ITEM_01]);
        self::assertSame([1], array_values(array_unique(array_diff_key($copies, [CollectionItemFixture::ITEM_01 => true]))));
    }

    /**
     * Who put a puzzle on a list the player shared ("Adding together"): theirs to keep, also once the list is public - a
     * person hidden from them stays hidden, an ended account is a former player, their own adds name nobody
     */
    public function testAnItemSaysWhoElseAddedIt(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $puzzles = [PuzzleFixture::PUZZLE_1000_04 => PlayerFixture::PLAYER_WITH_FAVORITES, PuzzleFixture::PUZZLE_500_02 => PlayerFixture::PLAYER_PRIVATE, PuzzleFixture::PUZZLE_1000_05 => null];
        $read = fn (): array => array_column(array_filter(
            $this->section($this->build(PlayerFixture::PLAYER_WITH_STRIPE), 'collection_items')->rows,
            static fn (array $row): bool => $row['collection_id'] === CollectionFixture::COLLECTION_STRIPE_TREFL,
        ), 'added_by', 'puzzle_id');

        self::assertSame([null], array_values(array_unique($read())));

        foreach ($puzzles as $puzzleId => $adderId) {
            $database->update('collection_item', ['added_by_id' => $adderId, 'added_by_someone_else' => 'true'], ['collection_id' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'puzzle_id' => $puzzleId]);
        }
        $database->update('collection', ['visibility' => 'public'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);

        $addedBy = $read();
        self::assertSame(
            [PlayerFixture::PLAYER_WITH_FAVORITES_NAME, 'Hidden Puzzler', 'Former player'],
            array_map(static fn (string $puzzleId): mixed => $addedBy[$puzzleId] ?? null, array_keys($puzzles)),
        );
    }

    public function testPrivateCollectionsAreOwnDataAndExportedForANonMemberToo(): void
    {
        $document = $this->build(PlayerFixture::PLAYER_REGULAR);

        $collectionIds = array_column($this->section($document, 'collections')->rows, 'collection_id');
        self::assertContains(CollectionFixture::COLLECTION_PRIVATE, $collectionIds);
    }

    public function testLendingIsSeenFromThePlayersSide(): void
    {
        $document = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);

        $lentOut = $this->section($document, 'lent_out')->rows;
        $holders = array_column($lentOut, 'current_holder_name');
        self::assertContains('Jane Doe', $holders, 'Somebody without an account keeps the typed name.');
        self::assertContains('John Doe', $holders);

        $janeDoe = array_values(array_filter($lentOut, static fn (array $row): bool => $row['current_holder_name'] === 'Jane Doe'))[0];
        self::assertFalse($janeDoe['current_holder_is_registered']);
        self::assertNull($janeDoe['current_holder_code']);

        $borrowedPuzzles = array_column($this->section($document, 'borrowed')->rows, 'owner_name', 'puzzle_id');
        self::assertSame('John Doe', $borrowedPuzzles[PuzzleFixture::PUZZLE_1500_02] ?? null);
        self::assertSame('John Doe', $borrowedPuzzles[PuzzleFixture::PUZZLE_3000] ?? null);

        $roles = array_unique(array_column($this->section($document, 'lend_borrow_history')->rows, 'my_role'));
        self::assertContains('owner,from', $roles);
        self::assertContains('to', $roles);
    }

    public function testSellSwapCarriesTheListCurrencyAndEveryEventMark(): void
    {
        $reserve = static fn (string $offer, string $for): object => self::getContainer()->get(MessageBusInterface::class)->dispatch(new MarkListingAsReserved($offer, PlayerFixture::PLAYER_WITH_STRIPE, $for));
        $reserve(SellSwapListItemFixture::SELLSWAP_01, 'Neighbour from the club');
        $reserve(SellSwapListItemFixture::SELLSWAP_02, '#player1');
        $document = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);

        $keptFor = array_column($this->section($document, 'sell_swap')->rows, 'reserved_for_name', 'sell_swap_item_id');
        self::assertSame('Neighbour from the club', $keptFor[SellSwapListItemFixture::SELLSWAP_01]);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $keptFor[SellSwapListItemFixture::SELLSWAP_02]);

        foreach ($this->section($document, 'sell_swap')->rows as $row) {
            self::assertSame($row['price'] === null ? null : 'GBP', $row['currency']);
        }

        $shown = array_column($this->section($document, 'sell_swap_events')->rows, 'currently_shown', 'sell_swap_item_id');
        self::assertTrue($shown[SellSwapListItemFixture::SELLSWAP_01]);
        self::assertTrue($shown[SellSwapListItemFixture::SELLSWAP_02]);
        self::assertFalse($shown[SellSwapListItemFixture::SELLSWAP_07], 'A past event stays in the export, just not shown on the site.');
    }

    /**
     * docs/features/multi-box/README.md "Around an offer of a box"
     */
    public function testAWholeBoxIsNamedAndAHiddenPuzzleInItIsNot(): void
    {
        self::bootKernel();
        $farAhead = new DateTimeImmutable('2099-01-01');
        $known = [$this->seedPuzzle(1000, 'Wombat Meadow'), $this->seedPuzzle(500, 'Bilby Station')];
        $hidden = $this->seedPuzzle(7753, 'Numbat Lighthouse', image: 'numbat.jpg', hideImageUntil: $farAhead);
        $secret = $this->seedPuzzle(7753, 'Numbat Station', hideUntil: $farAhead);
        $asIfNotKnown = $this->offeredAndSold($known);

        foreach ($asIfNotKnown as $row) {
            self::assertSame('Wombat Meadow', $row['puzzle_name']);
            self::assertSame('Bandicoot Days', $row['box_name']);
        }

        self::assertSame('Wombat Meadow; Bilby Station', $asIfNotKnown['sell_swap']['box_puzzles']);
        self::assertSame('Wombat Meadow; Bilby Station', $asIfNotKnown['sold_swapped']['box_puzzles']);

        foreach ([[$hidden, ...$known], [...$known, $hidden], [$secret, ...$known], [...$known, $secret]] as $puzzles) {
            self::assertSame($asIfNotKnown, $this->offeredAndSold($puzzles));
        }

        $nothingToShow = $this->offeredAndSold([$secret, $hidden]);
        self::assertSame(['Bandicoot Days', 'Bandicoot Days', 'Bandicoot Days'], array_column($nothingToShow, 'box_name'));
        self::assertStringNotContainsString('Numbat', (string) json_encode($nothingToShow));
        self::assertNull($this->section($this->build(PlayerFixture::PLAYER_WITH_STRIPE), 'sell_swap')->rows[0]['box_name'], 'One puzzle is no box.');
    }

    /**
     * The rows of a new seller with one offer at an event and one sale, without the ids and moments of its own
     *
     * @param non-empty-list<string> $puzzles
     * @return array{sell_swap: array<string, mixed>, sell_swap_events: array<string, mixed>, sold_swapped: array<string, mixed>}
     */
    private function offeredAndSold(array $puzzles): array
    {
        $seller = $this->seedPlayer('Olga');
        $offer = $this->seedBoxOffer($seller, $puzzles, 'Bandicoot Days');
        $this->seedBoxSale($seller, $puzzles, boxName: 'Bandicoot Days');
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO sell_swap_list_item_event (sell_swap_list_item_id, competition_id, added_at) VALUES (:offer, :event, '2026-01-01 12:00:00')",
            ['offer' => $offer, 'event' => CompetitionFixture::COMPETITION_WJPC_2024],
        );
        $document = $this->build($seller);
        $rows = [];

        foreach (['sell_swap', 'sell_swap_events', 'sold_swapped'] as $name) {
            $section = $this->section($document, $name);
            self::assertCount(1, $section->rows, $name);
            $rows[$name] = array_diff_key($section->rows[0], array_flip(['sell_swap_item_id', 'sold_swapped_item_id', 'added_at', 'sold_at']));
        }

        return $rows;
    }

    public function testACustomCurrencyIsTheOneTheSellerTypedIn(): void
    {
        $document = $this->build(PlayerFixture::PLAYER_ADMIN);

        self::assertSame('Kč', $document->about['sell_swap_currency']);
    }

    public function testOwnResultsCountPairsTheyAreAMemberOf(): void
    {
        $document = $this->build(PlayerFixture::PLAYER_REGULAR);

        // PUZZLE_1000_01 is in PLAYER_REGULAR's system collection; TIME_12 is a pair result on it
        $rows = array_values(array_filter(
            $this->section($document, 'collection_items')->rows,
            static fn (array $row): bool => $row['puzzle_id'] === PuzzleFixture::PUZZLE_1000_01,
        ));

        self::assertNotEmpty($rows);
        self::assertIsInt($rows[0]['my_solved_count']);
        self::assertGreaterThanOrEqual(1, $rows[0]['my_solved_count']);
        self::assertNotNull($rows[0]['my_first_solved_at']);
        self::assertStringStartsWith('http', (string) $rows[0]['puzzle_url']);
    }

    public function testDifficultyIsForMembersOnly(): void
    {
        $nonMember = $this->build(PlayerFixture::PLAYER_REGULAR);

        foreach ($nonMember->sections as $section) {
            foreach ($section->rows as $row) {
                if (array_key_exists('difficulty_tier', $row)) {
                    self::assertNull($row['difficulty_tier']);
                }
            }
        }

        $member = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertContains('difficulty_tier', $this->section($member, 'collection_items')->columns);
    }

    public function testAboutCarriesTheOwnersTimezone(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        // The download is the signed-in player's own: their row (byUserId) carries the time zone, byId() never does
        $owner = $container->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID);
        self::assertSame('Europe/London', $container->get(PuzzleLibraryExportBuilder::class)->build($owner)->about['timezone']);

        $public = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNull($public->timezone, 'Private data stays off the public profile row');
    }

    /**
     * docs/features/collections/home-collection/README.md "Photos of your copy": the number of photos of each copy, never
     * where they are - the objects are private
     */
    public function testCollectionItemsCountThePhotosOfTheCopyAndNeverSayWhereTheyAre(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, CollectionItemFixture::ITEM_01);
        self::assertNotNull($item);

        for ($i = 0; $i < 2; $i++) {
            $name = CopyPhotoLimits::directoryOf(PlayerFixture::PLAYER_WITH_STRIPE) . bin2hex(random_bytes(16));
            $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $name . '.jpg', $name . '-thumb.jpg', $i, 'Box ' . $i, null, TestClock::now()));
        }

        $entityManager->flush();
        $entityManager->clear();

        $player = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_WITH_STRIPE);
        $items = $this->section($container->get(PuzzleLibraryExportBuilder::class)->build($player), 'collection_items');

        self::assertContains('photos', $items->columns);
        $photos = array_column($items->rows, 'photos', 'collection_item_id');
        self::assertSame(2, $photos[CollectionItemFixture::ITEM_01]);
        self::assertSame([0], array_values(array_unique(array_diff_key($photos, [CollectionItemFixture::ITEM_01 => true]))));

        $everything = (string) json_encode($items->rows, JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString('private/copies', $everything);
        self::assertStringNotContainsString('-thumb.jpg', $everything);
        self::assertStringNotContainsString('Box 0', $everything, 'Captions are not exported either');
    }

    /**
     * docs/features/collections/home-collection/README.md "Selling and swapping": what a puzzle that left home kept, the
     * sale it links to, the photos as a count - never a key
     */
    public function testPreviouslyOwnedHasWhatTheCopyKeptAndThePhotosAsACount(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, CollectionItemFixture::ITEM_02);
        self::assertNotNull($item);
        $item->changeComment('In the attic');
        $path = CopyPhotoLimits::directoryOf(PlayerFixture::PLAYER_WITH_STRIPE) . 'kept-photo.jpg';
        $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $path, substr($path, 0, -4) . '-thumb.jpg', 0, null, null, TestClock::now()));
        $entityManager->flush();
        $entityManager->clear();

        $container->get(MessageBusInterface::class)->dispatch(new MarkPuzzleAsSoldOrSwapped(SellSwapListItemFixture::SELLSWAP_02, PlayerFixture::PLAYER_WITH_STRIPE, '#admin'));
        $entityManager->clear();

        $player = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_WITH_STRIPE);
        $section = $this->section($container->get(PuzzleLibraryExportBuilder::class)->build($player), 'previously_owned');

        self::assertCount(1, $section->rows);
        $row = $section->rows[0];
        self::assertSame('swapped', $row['how']);
        self::assertSame(1, $row['copies']);
        self::assertSame('In the attic', $row['comment']);
        self::assertSame('Puzzle Collection; My Ravensburger Collection; My Trefl Collection', $row['collections']);
        self::assertSame(1, $row['photos']);
        self::assertTrue($row['buyer_is_registered']);
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $row['puzzle_id']);
        self::assertStringNotContainsString('kept-photo', (string) json_encode($section->rows));

        // Nobody else's entries
        $other = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR);
        self::assertSame([], $this->section($container->get(PuzzleLibraryExportBuilder::class)->build($other), 'previously_owned')->rows);
    }

    /**
     * docs/features/galleries.md §4.7: the player's own uploads to events' Community photos, with the link to each file -
     * never an Official photo (the event's), never another player's
     */
    public function testEventPhotosAreThePlayersOwnCommunityUploads(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $own = Uuid::uuid7()->toString();
        $path = EventPhotoLimits::pathForCommunity(CompetitionFixture::COMPETITION_WJPC_2024);
        $connection->executeStatement(
            "INSERT INTO event_photo (id, competition_id, kind, community_uploader_id, path, rights_confirmed_at, created_at, held_for_reveal, hidden_at)
             VALUES (:id, :event, 'community', :player, :path, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', false, ' . TestClock::SQL_NOW . ')',
            ['id' => $own, 'event' => CompetitionFixture::COMPETITION_WJPC_2024, 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'path' => $path],
        );
        $connection->executeStatement(
            "INSERT INTO event_photo (id, competition_id, kind, community_uploader_id, path, rights_confirmed_at, created_at, held_for_reveal)
             VALUES (:id, :event, 'community', :player, :path, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', false)',
            ['id' => Uuid::uuid7()->toString(), 'event' => CompetitionFixture::COMPETITION_WJPC_2024, 'player' => PlayerFixture::PLAYER_REGULAR, 'path' => EventPhotoLimits::pathForCommunity(CompetitionFixture::COMPETITION_WJPC_2024)],
        );
        EventPhotoSeeding::official($connection, CompetitionFixture::COMPETITION_WJPC_2024, PlayerFixture::PLAYER_WITH_STRIPE, 1);

        $player = self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_WITH_STRIPE);
        $section = $this->section(self::getContainer()->get(PuzzleLibraryExportBuilder::class)->build($player), 'event_photos');

        self::assertCount(1, $section->rows);
        self::assertSame($own, $section->rows[0]['event_photo_id']);
        self::assertSame(CompetitionFixture::COMPETITION_WJPC_2024, $section->rows[0]['event_id']);
        self::assertTrue($section->rows[0]['hidden_by_event']);
        self::assertIsString($section->rows[0]['photo_url']);
        self::assertStringEndsWith('/original/' . $path, $section->rows[0]['photo_url']);
    }

    /**
     * The puzzles the player added to events (docs/features/collections/event-collections.md) - their own entries, also to
     * a series' list and to one that is turned off; never who else brings the puzzle
     */
    public function testEventPuzzlesHoldThePlayersOwnEntries(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $ofEvent = EventCollectionSeeding::ofEvent($connection, MarketplaceEventFixture::COMPETITION_SWAP_FAIR, enabled: false);
        $ofSeries = EventCollectionSeeding::ofSeries($connection, CompetitionSeriesFixture::SERIES_OFFLINE);
        $first = EventCollectionSeeding::entry($connection, $ofEvent, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_01, 200);
        $second = EventCollectionSeeding::entry($connection, $ofSeries, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_02, 100);
        EventCollectionSeeding::entry($connection, $ofEvent, PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_01);

        $rows = $this->section($this->build(PlayerFixture::PLAYER_WITH_STRIPE), 'event_puzzles')->rows;

        self::assertSame([$first, $second], array_column($rows, 'event_puzzle_id'));
        self::assertSame([MarketplaceEventFixture::COMPETITION_SWAP_FAIR, null], array_column($rows, 'event_id'));
        self::assertSame([null, CompetitionSeriesFixture::SERIES_OFFLINE], array_column($rows, 'event_series_id'));
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02], array_column($rows, 'puzzle_id'));
    }

    /**
     * The comments section (docs/features/data-export.md "comments"): the player's own words only - never another
     * player's comment on their result or anywhere else
     */
    public function testCommentsHoldOnlyThePlayersOwnWords(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $mine = Uuid::uuid7()->toString();
        $theirs = Uuid::uuid7()->toString();

        foreach ([[$mine, PlayerFixture::PLAYER_WITH_STRIPE, 'My own words'], [$theirs, PlayerFixture::PLAYER_ADMIN, 'Somebody else on the same result']] as [$id, $player, $text]) {
            $database->executeStatement(
                'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
                ['id' => $id, 'time' => PuzzleSolvingTimeFixture::TIME_18, 'player' => $player, 'content' => $text],
            );
        }

        $rows = $this->section($this->build(PlayerFixture::PLAYER_WITH_STRIPE), 'comments')->rows;

        self::assertSame([$mine], array_column($rows, 'comment_id'));
        self::assertSame('My own words', $rows[0]['text']);
        self::assertSame(PuzzleSolvingTimeFixture::TIME_18, $rows[0]['result_id']);
        self::assertSame('false', $rows[0]['is_reply']);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, (string) json_encode($rows));

        // The result's owner gets none of the comments on their result
        self::assertSame([], $this->section($this->build(PlayerFixture::PLAYER_WITH_FAVORITES), 'comments')->rows);
    }

    /**
     * The puzzle_qa sections (docs/features/data-export.md "puzzle_qa", the privacy policy's "part of your data
     * download"): the player's own questions, answers and tips - a deleted one too, its erased text null - and their
     * Helpful marks; never another player's words or id
     */
    public function testPuzzleQaHoldsThePlayersOwnEntriesAndHelpfulMarks(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $puzzle = PuzzleFixture::PUZZLE_1000_02;
        $question = Uuid::uuid7()->toString();
        $answer = Uuid::uuid7()->toString();
        $erased = Uuid::uuid7()->toString();
        $othersTip = Uuid::uuid7()->toString();

        $insert = static function (string $id, string $kind, string $player, string $content, null|string $questionId = null, bool $deleted = false) use ($database, $puzzle): void {
            $database->executeStatement(
                'INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at, deleted_at, deleted_by) VALUES (:id, :kind, :puzzle, :player, :question, :language, :content, ' . TestClock::SQL_NOW . ', ' . ($deleted ? TestClock::SQL_NOW . ", 'author'" : 'NULL, NULL') . ')',
                ['id' => $id, 'kind' => $kind, 'puzzle' => $puzzle, 'player' => $player, 'question' => $questionId, 'language' => 'de', 'content' => $content],
            );
        };
        $insert($question, 'question', PlayerFixture::PLAYER_ADMIN, 'Somebody else asks');
        $insert($answer, 'answer', PlayerFixture::PLAYER_WITH_STRIPE, 'My own answer', $question);
        $insert($erased, 'tip', PlayerFixture::PLAYER_WITH_STRIPE, '', deleted: true);
        $insert($othersTip, 'tip', PlayerFixture::PLAYER_ADMIN, 'Somebody else\'s tip');
        $database->executeStatement(
            'INSERT INTO puzzle_qa_helpful (entry_id, player_id, created_at) VALUES (:entry, :player, ' . TestClock::SQL_NOW . ')',
            ['entry' => $othersTip, 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $document = $this->build(PlayerFixture::PLAYER_WITH_STRIPE);
        $rows = $this->section($document, 'puzzle_qa')->rows;
        $byId = array_column($rows, null, 'entry_id');

        self::assertEqualsCanonicalizing([$answer, $erased], array_keys($byId));
        self::assertSame('answer', $byId[$answer]['kind']);
        self::assertSame($question, $byId[$answer]['question_id']);
        self::assertSame($puzzle, $byId[$answer]['puzzle_id']);
        self::assertSame('de', $byId[$answer]['language']);
        self::assertSame('My own answer', $byId[$answer]['text']);
        self::assertNull($byId[$answer]['deleted_at']);
        self::assertNull($byId[$erased]['text'], 'erased text is null');
        self::assertIsString($byId[$erased]['deleted_at']);
        self::assertSame('author', $byId[$erased]['deleted_by']);

        $marks = $this->section($document, 'puzzle_qa_helpful')->rows;
        self::assertSame([$othersTip], array_column($marks, 'entry_id'));
        self::assertSame('tip', $marks[0]['entry_kind']);

        $json = (string) json_encode([$rows, $marks]);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, $json, 'never another player\'s id');
        self::assertStringNotContainsString('Somebody else', $json, 'never another player\'s words');

        // The asker gets none of the answers to their question
        self::assertEqualsCanonicalizing([$question, $othersTip], array_column($this->section($this->build(PlayerFixture::PLAYER_ADMIN), 'puzzle_qa')->rows, 'entry_id'));
    }

    private function build(string $playerId): ExportDocument
    {
        self::bootKernel();
        $container = self::getContainer();

        $player = $container->get(GetPlayerProfile::class)->byId($playerId);

        return $container->get(PuzzleLibraryExportBuilder::class)->build($player);
    }

    private function section(ExportDocument $document, string $name): ExportSection
    {
        foreach ($document->sections as $section) {
            if ($section->name === $name) {
                return $section;
            }
        }

        self::fail(sprintf('No section %s', $name));
    }
}
