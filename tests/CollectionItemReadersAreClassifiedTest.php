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

    private const string FINISHED = 'Finishes or opens items of a To do or Ordered list, which are never owned.';

    /** Files touching collection items that never ask whether they count as owned */
    private const array CLASSIFIED = [
        'Api/V1/DeleteCollectionItemProcessor.php' => self::ONE_COLLECTION,
        'Controller/Collections/AddPuzzleToCollectionController.php' => self::EVERY_COLLECTION . ' The form leaves out the collections that hold the puzzle already.',
        'Controller/Collections/MovePuzzleToCollectionController.php' => self::EVERY_COLLECTION . ' The form leaves out the collections that hold the puzzle already.',
        'Controller/Collections/MarkCollectionItemDoneController.php' => self::FINISHED,
        'Controller/Collections/OpenCollectionItemAgainController.php' => self::FINISHED,
        'Controller/MyData/MyDataCellController.php' => self::ONE_COLLECTION,
        'Entity/CopyPhoto.php' => 'A photo belongs to one item.',
        'Entity/PreviouslyOwnedPuzzle.php' => self::LIMIT_ONLY,
        'MessageHandler/AddPuzzleToSharedCollectionHandler.php' => self::ONE_COLLECTION . ' The item\'s own event says whether it counts as owned - by the collection\'s owner.',
        'MessageHandler/ApprovePuzzleMergeRequestHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/BackfillRoundPuzzleRevealsHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/CopyPuzzlesToCollectionHandler.php' => self::ONE_COLLECTION . ' The item\'s own event says whether it counts as owned.',
        'MessageHandler/DeletePlayerHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/EditCollectionItemCommentHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/MarkCollectionItemDoneHandler.php' => self::FINISHED,
        'MessageHandler/MovePuzzleToCollectionHandler.php' => self::ONE_COLLECTION . ' CollectionItem::moveTo() says when the player got the puzzle.',
        'MessageHandler/MovePuzzlesToCollectionHandler.php' => self::ONE_COLLECTION . ' CollectionItem::moveTo() says when the player got the puzzle.',
        'MessageHandler/OpenCollectionItemAgainHandler.php' => self::FINISHED,
        'MessageHandler/PutCollectionItemBackHandler.php' => 'Undo of one tap: the item the switch took out, back into its own collection.',
        'MessageHandler/RemoveCollectionItemHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RemovePuzzleFromCollectionHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RemovePuzzleFromSharedCollectionHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RemovePuzzlesFromCollectionHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/RevertPuzzleMergeRequestHandler.php' => self::ANY_REFERENCE,
        'MessageHandler/SetCollectionItemCustomValuesHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/SetCollectionItemsCustomValueHandler.php' => self::ONE_COLLECTION,
        'MessageHandler/UndoPuzzleAddedToCollectionHandler.php' => 'Undo of one tap: the one item it created, checked to be the player\'s.',
        'Value/BareCollectionItem.php' => 'What one item holds - whether its collection counts as owned is asked beside it (goesAtOnce()).',
        'MessageHandler/UndoImportRowHandler.php' => 'The one item the row created (always in the main collection).',
        'Query/GetAccountDeletionSummary.php' => 'Says what the deletion takes: the puzzles in all the collections.',
        'Services/BorrowRequest/ClubsAskSql.php' => 'The shelf of an organization, to lend from after a yes (organization-collections.md O25) - never the holder\'s own puzzles.',
        'Query/GetCollectionLibrarians.php' => self::EVERY_COLLECTION . ' The organizations\' collections somebody looks after with their open puzzles - never anybody\'s own (organization-collections.md).',
        'Query/GetCollectionPuzzleIds.php' => self::EVERY_COLLECTION . ' The owner\'s filter of their own results - a list is one of them, a finished item too.',
        'Query/GetCollectionsSharedWithViewer.php' => self::EVERY_COLLECTION,
        'Query/GetDoneCollectionItems.php' => self::FINISHED,
        'Query/GetExportableCollectionItems.php' => self::EVERY_COLLECTION,
        'Query/GetMyDataPuzzles.php' => self::EVERY_COLLECTION . ' The totals above the table are GetMyCollectionTotals, which asks the rule.',
        'Query/GetOrganization.php' => self::EVERY_COLLECTION . ' An organization\'s collections with their open puzzles - never anybody\'s own (organization-collections.md).',
        'Query/GetOwnCopyPhotos.php' => 'Photos of one item, and those a listing may show: what an item holds stays when the type changes, so a photo never drops off a listing.',
        'Query/GetPlayerCollectionsWithCounts.php' => self::EVERY_COLLECTION,
        'Query/GetPuzzleMergeReviewQueue.php' => self::ANY_REFERENCE,
        'Query/GetPuzzlesOnSharedCollection.php' => self::ONE_COLLECTION,
        'Query/GetWhoAddedPuzzles.php' => 'Who put the items there, whatever the collection is for.',
        'Query/GetYourCopy.php' => self::ONE_COLLECTION . ' Next to it the names of the other collections holding the puzzle.',
        'Query/GetJoinedPuzzleOwnThings.php' => 'Whether the puzzle is in any collection of the player, for the words "in your collection" told to them alone.',
        'Query/IsPuzzleInUse.php' => self::ANY_REFERENCE,
        'Query/JustAddedPuzzle.php' => self::ANY_REFERENCE,
        'Repository/CopyPhotoRepository.php' => 'A photo belongs to one item.',
        'Services/CollectionItemRows.php' => 'Copies and moves what the given items hold - the caller chose them.',
        'Services/PuzzlesIntoCollection.php' => self::ONE_COLLECTION . ' The item\'s own event says whether it counts as owned.',
        'Services/OrganizationCollections/OrganizationCollectionHolders.php' => self::ONE_COLLECTION . ' A hand-over moves the items of the organization\'s collection given.',
        'Repository/DataImportRowRepository.php' => 'A re-read import asks whether a puzzle it put into the main collection is still there: that one only. The photos of an import ask for the owner\'s puzzle in it.',
        'Services/DataImport/ImportRowAnswers.php' => self::LIMIT_ONLY,
        'Services/DataImport/Reading/CopiesReader.php' => self::LIMIT_ONLY,
        'Services/AwaitedPuzzles.php' => self::FINISHED,
        'Services/ToDoItems.php' => self::FINISHED,
        'Services/Unlisted/UnlistedRowWriter.php' => self::LIMIT_ONLY,
        'Value/WishedPuzzle.php' => 'The open puzzles of Wishlist collections, which are never owned.',
    ];

    /**
     * Files asking the rule that also have statements for which the type does not matter: how many, and why. One more
     * statement without the rule fails until it is counted in here.
     */
    private const array PARTLY = [
        'Query/GetBorrowCandidates.php' => [1, 'The shelf of an organization: its collections of the type My puzzles, which have no finished items - asked on purpose, never the holder\'s own puzzles (organization-collections.md O2).'],
        'Query/GetCollectionItemCustomValues.php' => [5, 'Only numberTotalsOfViewer() without a picked collection means "my puzzles"; the others read the values of the items given or of one field in every collection.'],
        'Query/GetCollectionItems.php' => [4, 'Only ownedCopies() means "at home"; the others list or count one collection.'],
        'Query/GetImportAddScreen.php' => [1, 'The import writes owned puzzles into the main collection: "already there" looks at that one only.'],
        'Query/GetOrganizationCollectionLoans.php' => [11, 'The shelf of an organization: its collections of the type My puzzles, which have no finished items - asked on purpose, never the holder\'s own puzzles (organization-collections.md O2).'],
        'Query/SearchPuzzle.php' => [2, 'Only "Unsolved" means "my puzzles"; the Library (main collection) and one picked collection are the collection itself.'],
    ];

    /**
     * Statements that see finished items of a To do or Ordered list too (neither OpenCollectionItem nor
     * OwnedCollectionItem, which leaves those lists out altogether): how many, and why. What somebody else reads, and
     * every count next to a list, asks OpenCollectionItem - a finished item tells what the owner solved or got
     * (DoneItemsPrivacyCanaryTest).
     */
    private const array FINISHED_TOO = [
        'MessageHandler/BackfillRoundPuzzleRevealsHandler.php' => [1, self::ANY_REFERENCE],
        'Query/GetAccountDeletionSummary.php' => [1, 'What the deletion takes, told to the owner.'],
        'Query/GetBorrowCandidates.php' => [1, 'The shelf of an organization: its collections of the type My puzzles, which have no finished items - asked on purpose, never the holder\'s own puzzles (organization-collections.md O2).'],
        'Query/GetCollectionItemCustomValues.php' => [5, 'The values of the items given, or the owner\'s own numbers (My data).'],
        'Query/GetCollectionPuzzleIds.php' => [1, 'The owner\'s filter of their own results: a solved puzzle of a To do list is finished there, and the owner looks for it.'],
        'Query/GetCollectionsSharedWithViewer.php' => [1, 'The main collection, where nothing is finished.'],
        'Query/GetExportableCollectionItems.php' => [1, 'The owner\'s own backup: everything they wrote down.'],
        'Query/GetImportAddScreen.php' => [1, 'The main collection, where nothing is finished.'],
        'Query/GetJoinedPuzzleOwnThings.php' => [1, 'Told to the owner alone: a finished item moved to the older puzzle as well.'],
        'Query/GetMyDataPuzzles.php' => [3, 'The owner\'s own table: everything they wrote down - its rows, how many there are, and whether one of them has a comment (only then is the filter "With a comment" offered).'],
        'Query/GetOrganizationCollectionLoans.php' => [11, 'The shelf of an organization: its collections of the type My puzzles, which have no finished items - asked on purpose, never the holder\'s own puzzles (organization-collections.md O2).'],
        'Query/GetOwnCopyPhotos.php' => [2, 'Photos of one item, and those on a listing of the owner\'s copy.'],
        'Query/GetPlayerCollectionsWithCounts.php' => [1, 'The main collection, where nothing is finished.'],
        'Query/GetPuzzleMergeReviewQueue.php' => [1, self::ANY_REFERENCE],
        'Query/GetWhoAddedPuzzles.php' => [1, 'A name per item id for a list the caller already has - a finished item adds nothing to it.'],
        'Query/GetYourCopy.php' => [1, 'One item of the owner\'s.'],
        'Query/JustAddedPuzzle.php' => [2, self::ANY_REFERENCE],
        'Query/SearchPuzzle.php' => [1, 'The main collection, where nothing is finished.'],
        'Repository/DataImportRowRepository.php' => [3, 'The main collection, where nothing is finished.'],
        'Services/BorrowRequest/ClubsAskSql.php' => [1, 'The shelf of an organization, to lend from after a yes: its collections of the type My puzzles, which have no finished items - asked on purpose, never the holder\'s own puzzles (organization-collections.md O2, O25).'],
    ];

    /** @var null|array<string, string> the tests read the same files - scanned once */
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

    public function testEveryStatementThatSeesFinishedItemsIsCounted(): void
    {
        $finishedToo = [];

        foreach (self::readers() as $relative => $code) {
            $statements = preg_match_all('/\b(?:FROM|JOIN)\s+collection_item\b/', $code)
                - substr_count($code, 'OwnedCollectionItem::')
                - substr_count($code, 'OpenCollectionItem::');

            if ($statements > 0) {
                $finishedToo[$relative] = $statements;
            }
        }

        ksort($finishedToo);

        self::assertSame(array_map(static fn (array $statements): int => $statements[0], self::FINISHED_TOO), $finishedToo, 'A statement over collection_item that also reads the finished items of To do and Ordered lists: ask OpenCollectionItem, or count it in FINISHED_TOO with the reason (docs/features/collections/types-and-look.md "Done").');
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
