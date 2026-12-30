<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Value\CollectionOrder alone decides the order of a player's collections (docs/features/collections/types-and-look.md
 * "Library page"). Whoever reads them either places the main collection with CollectionOrder::withMain() or is here with
 * the reason why there is no main collection to place.
 */
final class CollectionOrderIsSaidOnceTest extends TestCase
{
    private const array QUERIES = ['GetPlayerCollections', 'GetPlayerCollectionsWithCounts', 'GetExportableCollections'];

    private const array WITHOUT_THE_MAIN_ONE = [
        'Api/V1/PlayerCollectionItemsResponseProvider.php' => 'finds one collection by its id',
        'Api/V1/PlayerCollectionsResponseProvider.php' => 'another player\'s custom collections - the endpoint never lists the main one',
        'Component/PuzzleSearch.php' => 'the "list" filter: the main one is a list of its own above the group of collections',
        'Controller/Collections/CollectionLabelsController.php' => 'checks that a collection is the player\'s own',
        'Controller/Collections/LendSelectedPuzzlesController.php' => 'checks that a collection is the player\'s own',
        'Controller/Collections/MarkSelectedPuzzlesSolvedController.php' => 'checks that a collection is the player\'s own',
        'Controller/Collections/PrintCollectionController.php' => 'checks that a collection is the player\'s own',
        'Controller/Collections/RemoveSelectedPuzzlesController.php' => 'checks that a collection is the player\'s own',
        'Controller/Collections/SetFieldOnSelectedPuzzlesController.php' => 'checks that a collection is the player\'s own',
        'Controller/SellSwap/MarkAsSoldSwappedController.php' => 'offers the lists of sold puzzles - the main one is none',
        'Services/AddFormWhoSees.php' => 'names one collection by its id',
    ];

    public function testWhoeverListsTheCollectionsPlacesTheMainOne(): void
    {
        $without = [];

        foreach (self::sources() as $path => $code) {
            $reads = array_filter(self::QUERIES, static fn (string $query): bool => preg_match('/->' . lcfirst($query) . '\s*->by/', $code) === 1);

            if ($reads !== [] && !str_contains($code, 'CollectionOrder::withMain(')) {
                $without[] = $path;
            }
        }

        sort($without);
        self::assertSame(array_keys(self::WITHOUT_THE_MAIN_ONE), $without);
    }

    public function testEveryListOfThemIsOrderedByTheRule(): void
    {
        foreach (self::QUERIES as $query) {
            $code = self::sources()['Query/' . $query . '.php'];

            self::assertStringContainsString('CollectionOrder::sql(', $code, $query);
            self::assertStringContainsString('CollectionOrder::sqlBeforeMain(', $code, $query);
        }

        // The places are read and written nowhere else
        $knows = array_keys(array_filter(self::sources(), static fn (string $code): bool => str_contains($code, 'main_collection_position') || str_contains($code, 'mainCollectionPosition')));
        sort($knows);
        self::assertSame(['Entity/Player.php', 'Value/CollectionOrder.php'], $knows);
    }

    /**
     * @return array<string, string> path => code
     */
    private static function sources(): array
    {
        $sources = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../src')->name('*.php') as $file) {
            $sources[$file->getRelativePathname()] = $file->getContents();
        }

        return $sources;
    }
}
