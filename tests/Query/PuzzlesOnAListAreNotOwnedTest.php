<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetAiExportRows;
use SpeedPuzzling\Web\Query\GetBorrowCandidates;
use SpeedPuzzling\Web\Query\GetCollectionItemCustomValues;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetExportableCollectionItems;
use SpeedPuzzling\Web\Query\GetGettingStartedProgress;
use SpeedPuzzling\Web\Query\GetImportPuzzleCandidates;
use SpeedPuzzling\Web\Query\GetInsightsFingerprint;
use SpeedPuzzling\Web\Query\GetInsightsRatingInputs;
use SpeedPuzzling\Web\Query\GetInsightsResolveCandidates;
use SpeedPuzzling\Web\Query\GetInsightsShelf;
use SpeedPuzzling\Web\Query\GetInsightsSoloResults;
use SpeedPuzzling\Web\Query\GetMyCollectionTotals;
use SpeedPuzzling\Web\Query\GetMyDataPuzzles;
use SpeedPuzzling\Web\Query\GetOwnCopiesOfPuzzles;
use SpeedPuzzling\Web\Query\GetPersonalEstimates;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Query\GetPuzzlePickerSuggestions;
use SpeedPuzzling\Web\Query\GetPuzzlesNeedingImprovement;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\Insights\RatingSolvedPuzzle;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\BorrowRequest\BorrowAskSheetBuilder;
use SpeedPuzzling\Web\Services\MultiscanEligibility;
use SpeedPuzzling\Web\Services\PuzzleTextSearch;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\AiExport;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\MultiscanAction;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzlePickerCriteria;
use SpeedPuzzling\Web\Value\PuzzleSearchList;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A puzzle only on a list of the player's (an ordered one, a sold one…) is not a puzzle they own
 * (docs/features/collections/types-and-look.md "Owned - one rule"): every surface that means "my puzzles" is asked twice
 * about the same puzzle in the same collection - as "My puzzles" it answers yes, as a list no - and what shows the
 * collection itself keeps showing it. A new surface goes into one of the two lists.
 */
final class PuzzlesOnAListAreNotOwnedTest extends KernelTestCase
{
    use BorrowSeeding;

    private string $player;
    private string $puzzle;
    private string $otherPuzzle;
    private string $collection;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->player = $this->seedPlayer('Collector');
        $this->puzzle = $this->seedPuzzle(1000, 'Harbour Of Lists', ManufacturerFixture::MANUFACTURER_RAVENSBURGER);
        $this->otherPuzzle = $this->seedPuzzle(1000, 'Lighthouse Of Lists', ManufacturerFixture::MANUFACTURER_RAVENSBURGER);
        $this->collection = $this->seedCustomCollection($this->player, true);
        $this->seedOwned($this->player, $this->puzzle, $this->collection);
        $this->seedOwned($this->player, $this->otherPuzzle, $this->collection);
    }

    public function testEverySurfaceOfOwnPuzzlesAsksTheType(): void
    {
        $asker = $this->seedPlayer('Asker');
        $this->seedFavorite($asker, $this->player);
        $this->seedWished($asker, $this->puzzle);
        $this->database()->insert('puzzle_difficulty', ['puzzle_id' => $this->otherPuzzle, 'difficulty_score' => 1.5, 'difficulty_tier' => 4, 'confidence' => 'high', 'sample_size' => 50, 'computed_at' => TestClock::now()->format('Y-m-d H:i:s')]);
        $this->seedPricePaid(12);

        $surfaces = $this->ownedSurfaces($asker);
        $everywhere = array_fill_keys(array_keys($surfaces), true);
        $nowhere = array_fill_keys(array_keys($surfaces), false);

        self::assertSame($everywhere, $this->answers($surfaces), 'In a collection of "My puzzles"');

        // A "My puzzles" collection of an organization (docs/features/collections/organization-collections.md O2): the
        // club's puzzles, not its holder's
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => $this->collection]);
        self::assertSame($nowhere, $this->answers($surfaces), 'In a collection of an organization');
        $this->database()->executeStatement('UPDATE collection SET organization_id = NULL WHERE id = :id', ['id' => $this->collection]);
        self::assertSame($everywhere, $this->answers($surfaces), 'Detached again');

        $this->changeType($this->collection, CollectionType::Ordered);
        self::assertSame($nowhere, $this->answers($surfaces), 'In a collection that does not count as owned');

        // In the main collection too: owned again, whatever the list says
        $this->seedOwned($this->player, $this->puzzle);
        $this->seedOwned($this->player, $this->otherPuzzle);
        $this->seedCollectionVisibility($this->player, true);
        self::assertSame([...$everywhere, 'My data: the sum of "Price paid"' => false], $this->answers($surfaces), 'On the list and in the main collection');

        $this->database()->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND collection_id IS NULL', ['player' => $this->player]);
        $this->changeType($this->collection, CollectionType::Owned);
        self::assertSame($everywhere, $this->answers($surfaces), 'Back as "My puzzles", with everything the items held');
    }

    public function testTheListItselfStillShowsItsPuzzles(): void
    {
        $this->changeType($this->collection, CollectionType::List);
        $container = self::getContainer();
        $statuses = $this->statuses();

        self::assertSame([$this->collection => 'Shelf'], $statuses->puzzleCollections[$this->puzzle], 'The puzzle\'s menu names the list');

        $items = $container->get(GetCollectionItems::class);
        self::assertContains($this->puzzle, array_column($items->byCollectionAndPlayer($this->collection, $this->player), 'puzzleId'));
        self::assertSame(2, $items->countByCollectionAndPlayer($this->collection, $this->player));
        self::assertNotNull($items->getByPuzzleIdAndPlayerId($this->puzzle, $this->player, $this->collection));

        self::assertSame([$this->collection], array_column($container->get(GetPuzzleCollections::class)->byPlayerAndPuzzle($this->player, $this->puzzle), 'collectionId'));
        self::assertTrue($this->isPicked(['collections' => [$this->collection]]), 'Picked by name, the list is the Puzzle Picker\'s source');
        self::assertTrue($this->isPicked(['source' => 'not_mine']), '... and its puzzles are among the ones the player does not have');
        self::assertTrue($this->isFound('collection:' . $this->collection), 'Picked by name in the puzzle database');
        self::assertSame(2, $container->get(GetMyCollectionTotals::class)->ofPlayer($this->player, $this->collection)->puzzles, 'My data narrowed to the list counts what is in it');
        self::assertSame(2, $container->get(GetMyDataPuzzles::class)->page($this->player, MyDataCriteria::fromUserInput(['tab' => 'puzzles']))->total, 'My data lists everything the player wrote down');
        self::assertCount(2, $container->get(GetExportableCollectionItems::class)->byPlayerId($this->player), 'The export too');

        $again = $container->get(MultiscanEligibility::class)->check(MultiscanAction::AddToLibrary, [$this->puzzle], $statuses, $this->collection);
        self::assertSame(['already_in_collection'], array_values($again->skipped));
    }

    public function testTheOwnerOfAListCanAskToBorrowItsPuzzles(): void
    {
        $owner = $this->seedPlayer('Owner');
        $this->seedFavorite($this->player, $owner);
        $this->seedCollectionVisibility($owner, true);
        $this->seedOwned($owner, $this->puzzle);
        $this->seedWished($this->player, $this->puzzle);
        $builder = self::getContainer()->get(BorrowAskSheetBuilder::class);

        self::assertSame([], $builder->build($this->player, [$this->puzzle], $this->statuses())->owners, 'Nobody borrows a puzzle they have');

        $this->changeType($this->collection, CollectionType::List);
        self::assertSame([$owner], array_keys($builder->build($this->player, [$this->puzzle], $this->statuses())->owners));
    }

    /**
     * Solved puzzles need real results: PUZZLE_500_01 of PLAYER_REGULAR sits in COLLECTION_FAVORITES only.
     */
    public function testASolvedPuzzleOfAListIsNotOnTheInsightsShelf(): void
    {
        $container = self::getContainer();
        $now = TestClock::now();
        $soloResults = static fn (): array => array_values(array_unique(array_column(array_filter(
            $container->get(GetInsightsSoloResults::class)->forPlayer(PlayerFixture::PLAYER_REGULAR),
            static fn (object $result): bool => $result->puzzleId === PuzzleFixture::PUZZLE_500_01,
        ), 'onShelf')));
        $resolve = static fn (): array => array_column(array_filter(
            $container->get(GetInsightsResolveCandidates::class)->lastSolvedBefore(PlayerFixture::PLAYER_REGULAR, $now->modify('+1 day'), $now),
            static fn (array $candidate): bool => $candidate['puzzle']->puzzleId === PuzzleFixture::PUZZLE_500_01,
        ), 'on_shelf');

        $rating = static fn (): array => array_column(array_filter(
            $container->get(GetInsightsRatingInputs::class)->solvedPuzzles(PlayerFixture::PLAYER_REGULAR, 500)['puzzles'],
            static fn (RatingSolvedPuzzle $solved): bool => $solved->puzzleId === PuzzleFixture::PUZZLE_500_01,
        ), 'onShelf');

        self::assertSame([[true], [true], [true]], [$soloResults(), $resolve(), $rating()]);

        $this->changeType(CollectionFixture::COLLECTION_FAVORITES, CollectionType::Sold);

        self::assertSame([[false], [false], [false]], [$soloResults(), $resolve(), $rating()]);
    }

    public function testAChangedTypeRefreshesTheInsightsCache(): void
    {
        $fingerprint = fn (): string => self::getContainer()->get(GetInsightsFingerprint::class)->forPlayer($this->player);
        $owned = $fingerprint();

        $this->changeType($this->collection, CollectionType::Sold);
        $sold = $fingerprint();
        self::assertNotSame($owned, $sold);

        $this->changeType($this->collection, CollectionType::Ordered);
        self::assertNotSame($sold, $fingerprint(), 'The type itself is in it');

        $this->changeType($this->collection, CollectionType::Owned);
        self::assertSame($owned, $fingerprint());
    }

    /**
     * @return array<string, \Closure(): bool> does this surface say that the player owns the puzzle?
     */
    private function ownedSurfaces(string $asker): array
    {
        $container = self::getContainer();
        $puzzle = $this->puzzle;
        $player = $this->player;
        $unsolved = $container->get(GetUnsolvedPuzzles::class);

        return [
            'Unsolved: the list' => static fn (): bool => in_array($puzzle, array_column($unsolved->byPlayerId($player), 'puzzleId'), true),
            'Unsolved: the count' => static fn (): bool => $unsolved->countByPlayerId($player) === 2,
            'Unsolved: one puzzle' => static fn (): bool => $unsolved->byPuzzleIdAndPlayerId($puzzle, $player) !== null,
            'Statuses: in my collection' => fn (): bool => in_array($puzzle, $this->statuses()->collection, true),
            'Statuses: unsolved' => fn (): bool => in_array($puzzle, $this->statuses()->unsolved, true),
            'Multiscan: nothing to wish for' => fn (): bool => $container->get(MultiscanEligibility::class)->check(MultiscanAction::AddToWishlist, [$puzzle], $this->statuses())->skipped === [$puzzle => 'already_in_library'],
            'Insights: the shelf' => static fn (): bool => in_array($puzzle, array_map(static fn (object $shelf): string => $shelf->puzzle->puzzleId, $container->get(GetInsightsShelf::class)->unsolved($player)), true),
            'Puzzle page: hardest in your collection' => static fn (): bool => $container->get(GetPersonalEstimates::class)->collectionRank($player, $puzzle, 1000, 1.0)->inCollection,
            '... among the others in it' => static fn (): bool => $container->get(GetPersonalEstimates::class)->collectionRank($player, $puzzle, 1000, 1.0)->others === 1,
            'Puzzle Picker: mine' => fn (): bool => $this->isPicked(['source' => 'mine']),
            'Puzzle Picker: not mine' => fn (): bool => $this->isPicked(['source' => 'not_mine']) === false,
            'Puzzle database: unsolved' => fn (): bool => $this->isFound('unsolved'),
            'Somebody who may borrow it' => static fn (): bool => $container->get(GetBorrowCandidates::class)->forPuzzles($asker, [$puzzle]) !== [],
            'My data: the totals' => static fn (): bool => $container->get(GetMyCollectionTotals::class)->ofPlayer($player, null)->puzzles === 2,
            'My data: the sum of "Price paid"' => static fn (): bool => $container->get(GetCollectionItemCustomValues::class)->numberTotalsOfViewer(['price_paid'], $player, null)['price_paid']['sum'] === 12,
            'Site search: in your collection' => static fn (): bool => isset($container->get(GetOwnCopiesOfPuzzles::class)->ofPlayer($player, [$puzzle])[$puzzle]),
            'The sold dialog: copies' => static fn (): bool => $container->get(GetCollectionItems::class)->ownedCopies($player, $puzzle) === 1,
            'Puzzles to improve: barcodes to scan at home' => static fn (): bool => $container->get(GetPuzzlesNeedingImprovement::class)->countBarcodesToScanInCollections($player) === 2,
            'AI export: shelf' => static fn (): bool => in_array(['playerId' => $player, 'puzzleId' => $puzzle], array_map(
                static fn (array $row): array => ['playerId' => $row['playerId'], 'puzzleId' => $row['puzzleId']],
                iterator_to_array($container->get(GetAiExportRows::class)->rows(AiExport::Shelf), false),
            ), true),
            'Data import: the player\'s puzzle first' => static fn (): bool => $container->get(GetImportPuzzleCandidates::class)->exactHits([[
                'id' => Uuid::uuid7()->toString(),
                'pieces' => 1000,
                'manufacturerId' => null,
                'ownId' => null,
                'names' => [['line' => PuzzleTextSearch::nameLine('Harbour Of Lists'), 'how' => 'name']],
                'eans' => [],
                'codes' => [],
            ]], $player, TestClock::now())[0]['isPlayers'],
            'Getting started: a puzzle you own' => static fn (): bool => $container->get(GetGettingStartedProgress::class)->forPlayer($container->get(GetPlayerProfile::class)->byId($player))->hasPuzzleInLibrary,
        ];
    }

    /**
     * What every surface answers now - asked again each time, the data changes between the calls
     *
     * @phpstan-impure
     * @param array<string, \Closure(): bool> $surfaces
     * @return array<string, bool>
     */
    private function answers(array $surfaces): array
    {
        return array_map(static fn (\Closure $owns): bool => $owns(), $surfaces);
    }

    private function statuses(): UserPuzzleStatuses
    {
        $query = self::getContainer()->get(GetUserPuzzleStatuses::class);
        $query->reset();

        return $query->byPlayerId($this->player);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function isPicked(array $query): bool
    {
        $criteria = PuzzlePickerCriteria::fromQuery(['seed' => 'abcd1234', 'solved' => 'any', ...$query], true, insightsAllowed: true);
        $pick = self::getContainer()->get(GetPuzzlePickerSuggestions::class)->pick($criteria, $this->player, 1000);

        foreach ($pick->suggestions as $suggestion) {
            if ($suggestion->puzzleId === $this->puzzle) {
                self::assertSame(in_array($this->puzzle, $this->statuses()->collection, true), $suggestion->inMyCollection, 'The card says "in my collection" only for an own puzzle');

                return true;
            }
        }

        return false;
    }

    private function isFound(string $listValue): bool
    {
        $list = PuzzleSearchList::tryFrom($listValue);
        self::assertNotNull($list);

        $found = self::getContainer()->get(SearchPuzzle::class)->byUserInput(null, null, PiecesRange::any(), null, 'most-solved', 0, 200, list: $list, listPlayerId: $this->player);

        return in_array($this->puzzle, array_column($found, 'puzzleId'), true);
    }

    private function seedPricePaid(int $price): void
    {
        $field = Uuid::uuid7()->toString();
        $this->database()->insert('player_custom_field', [
            'id' => $field,
            'player_id' => $this->player,
            'name' => 'Price paid',
            'standard_key' => 'price_paid',
            'type' => 'number',
            'choices' => '[]',
            'for_results' => 'false',
            'for_collection_items' => 'true',
            'position' => 0,
            'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
        ]);
        $this->database()->executeStatement(
            'UPDATE collection_item SET custom_values = :values WHERE player_id = :player AND puzzle_id = :puzzle',
            ['values' => json_encode([$field => $price], JSON_THROW_ON_ERROR), 'player' => $this->player, 'puzzle' => $this->puzzle],
        );
    }

    private function changeType(string $collectionId, CollectionType $type): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $collection = $entityManager->find(Collection::class, $collectionId);
        self::assertNotNull($collection);
        $collection->changeType($type);
        $entityManager->flush();
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
