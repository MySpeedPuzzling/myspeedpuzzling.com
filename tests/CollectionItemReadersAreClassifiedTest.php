<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A collection can be a list of puzzles the player does not have (a wishlist, ordered, sold… -
 * docs/features/collections/types-and-look.md "Owned - one rule"), so "there is a collection item" no longer means "the
 * player owns it". Raw SQL is invisible to PHPStan, so every file whose code (comments aside) touches collection items
 * either asks the one rule - OwnedCollectionItem in SQL, CollectionItem::countsAsOwned() / CollectionItemRepository::
 * findOwned…() in PHP - or is classified here with the reason why the type does not matter to it, or fails this test
 * until its author has decided. What the rule does on each surface: PuzzlesOnAListAreNotOwnedTest (Query, MessageHandler).
 */
final class CollectionItemReadersAreClassifiedTest extends TestCase
{
    private const string ONE_COLLECTION = 'One named item or collection: the player acts on what is in it, whatever the collection is for.';

    private const string EVERY_COLLECTION = 'Names, counts or lists what is in each collection, with the collection - a list is one of them.';

    private const string ANY_REFERENCE = 'Integrity: every row that points at the puzzle or the player counts, whatever its collection is for.';

    private const string LIMIT_ONLY = 'Reads no item: only the limit CollectionItem::MAX_COPIES.';

    /** Files touching collection items that never ask whether they count as owned */
    private const array CLASSIFIED = [
        'Api/V1/DeleteCollectionItemProcessor.php' => self::ONE_COLLECTION,
        'Controller/Collections/AddPuzzleToCollectionController.php' => self::EVERY_COLLECTION . ' The form leaves out the collections that hold the puzzle already.',
        'Controller/Collections/MovePuzzleToCollectionController.php' => self::EVERY_COLLECTION . ' The form leaves out the collections that hold the puzzle already.',
        'Controller/MyData/MyDataCellController.php' => self::ONE_COLLECTION,
        'Controller/MyData/MyDataPuzzleRowController.php' => self::ONE_COLLECTION,
        'Entity/CopyPhoto.php' => 'A photo belongs to one item.',
        'Entity/PreviouslyOwnedPuzzle.php' => self::LIMIT_ONLY,
        'MessageHandler/AddCopyPhotoHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/AddPuzzleToCollectionHandler.php' => self::ONE_COLLECTION . ' The item\'s own event says whether it counts as owned.',
        'MessageHandler/ApprovePuzzleMergeRequestHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/BackfillRoundPuzzleRevealsHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/ChangeCollectionItemCopiesHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/CopyPuzzlesToCollectionHandler.php' => self::ONE_COLLECTION . ' The item\'s own event says whether it counts as owned.',
        'MessageHandler/DeletePlayerHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/EditCollectionItemCommentHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/MovePuzzleToCollectionHandler.php' => self::ONE_COLLECTION . ' CollectionItem::moveTo() says when the player got the puzzle.',
        'MessageHandler/MovePuzzlesToCollectionHandler.php' => self::ONE_COLLECTION . ' CollectionItem::moveTo() says when the player got the puzzle.',
        'MessageHandler/RemoveCollectionItemHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RemovePuzzleFromCollectionHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RemovePuzzlesFromCollectionHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RevertPuzzleMergeRequestHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/SetCollectionItemCustomValuesHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/SetCollectionItemsCustomValueHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/UndoImportRowHandler.php' => 'The one item the row created (always in the main collection).',
        'Query/GetAccountDeletionSummary.php' => 'Says what the deletion takes: the puzzles in all the collections.',
        'Query/GetCollectionsSharedWithViewer.php' => self::EVERY_COLLECTION,
        'Query/GetExportableCollectionItems.php' => self::EVERY_COLLECTION,
        'Query/GetMyDataPuzzles.php' => self::EVERY_COLLECTION . ' The totals above the table are GetMyCollectionTotals, which asks the rule.',
        'Query/GetOwnCopyPhotos.php' => 'Photos of one item, and those a listing may show: what an item holds stays when the type changes, so a photo never drops off a listing.',
        'Query/GetPlayerCollectionsWithCounts.php' => self::EVERY_COLLECTION,
        'Query/GetPuzzleCollections.php' => self::EVERY_COLLECTION,
        'Query/GetPuzzleMergeReviewQueue.php' => self::ANY_REFERENCE,
        'Query/GetYourCopy.php' => self::ONE_COLLECTION . ' Next to it the names of the other collections holding the puzzle.',
        'Query/IsPuzzleInUse.php' => self::ANY_REFERENCE,
        'Repository/CopyPhotoRepository.php' => 'A photo belongs to one item.',
        'Services/CollectionItemRows.php' => 'Copies and moves what the given items hold - the caller chose them.',
        'Services/DataImport/ImportRowAnswers.php' => self::LIMIT_ONLY,
        'Services/DataImport/Reading/CopiesReader.php' => self::LIMIT_ONLY,
        'Services/Unlisted/UnlistedRowWriter.php' => self::LIMIT_ONLY,
    ];

    /**
     * Files asking the rule that also have statements for which the type does not matter: how many, and why. One more
     * statement without the rule fails until it is counted in here.
     */
    private const array PARTLY = [
        'Query/GetCollectionItemCustomValues.php' => [5, 'Only numberTotalsOfViewer() without a picked collection means "my puzzles"; the others read the values of the items given or of one field in every collection.'],
        'Query/GetCollectionItems.php' => [3, 'Only ownedCopies() means "at home"; the others list or count one collection.'],
        'Query/GetImportAddScreen.php' => [1, 'The import writes owned puzzles into the main collection: "already there" looks at that one only.'],
        'Query/SearchPuzzle.php' => [2, 'Only "Unsolved" means "my puzzles"; the Library (main collection) and one picked collection are the collection itself.'],
    ];

    /** @var null|array<string, string> both tests read the same files - scanned once */
    private static null|array $readers = null;

    public function testEveryReaderOfCollectionItemsDecidesWhetherAListCounts(): void
    {
        $unclassified = [];
        $stale = self::CLASSIFIED;

        foreach (self::readers() as $relative => $code) {
            if (self::asksTheRule($code)) {
                continue;
            }

            unset($stale[$relative]);

            if (array_key_exists($relative, self::CLASSIFIED) === false) {
                $unclassified[] = $relative;
            }
        }

        sort($unclassified);

        self::assertSame([], $unclassified, 'These files touch collection items without deciding about a collection that does not count as owned (docs/features/collections/types-and-look.md). Use OwnedCollectionItem / CollectionItemRepository::findOwned…() where an item means "the player has the puzzle", or classify the file here with the reason - and add the surface to PuzzlesOnAListAreNotOwnedTest.');
        self::assertSame([], array_keys($stale), 'These files now ask the rule or no longer touch collection items - remove them from the list.');
    }

    public function testEveryStatementOfAFileThatAsksTheRuleAsksItOrIsCounted(): void
    {
        $without = [];

        foreach (self::readers() as $relative => $code) {
            $statements = preg_match_all('/\b(?:FROM|JOIN)\s+collection_item\b/', $code) - substr_count($code, 'OwnedCollectionItem::');

            if (self::asksTheRule($code) && $statements > 0) {
                $without[$relative] = $statements;
            }
        }

        ksort($without);

        self::assertSame(array_map(static fn (array $partly): int => $partly[0], self::PARTLY), $without, 'A statement over collection_item without OwnedCollectionItem in a file that uses it elsewhere: ask the rule, or count it in PARTLY with the reason.');
    }

    private static function asksTheRule(string $code): bool
    {
        return preg_match('/\bOwnedCollectionItem::|\bcountsAsOwned\b|->findOwnedBy/', $code) === 1;
    }

    /**
     * @return array<string, string> path relative to src/ => its code without comments
     */
    private static function readers(): array
    {
        if (self::$readers !== null) {
            return self::$readers;
        }

        $root = (string) realpath(__DIR__ . '/../src');
        $readers = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            // Tokenizing all of src takes a second - only what can match
            if (str_contains($code, 'collection_item') === false && str_contains($code, 'CollectionItem') === false) {
                continue;
            }

            $code = implode('', array_map(
                static fn (\PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
                \PhpToken::tokenize($code),
            ));

            if (preg_match('/\bcollection_item\b|\bCollectionItem(?:Repository|Rows)?\b/', $code) === 1) {
                $readers[substr($file->getPathname(), strlen($root) + 1)] = $code;
            }
        }

        return self::$readers = $readers;
    }
}
