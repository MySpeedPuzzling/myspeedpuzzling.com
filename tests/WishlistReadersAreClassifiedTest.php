<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A player wishes for a puzzle on the built-in wishlist or in a Wishlist collection
 * (docs/features/collections/types-and-look.md "The Wishlist type"), so "there is a wish_list_item" no longer answers
 * "does the player wish for it?". Every file whose code (comments aside) reads that table, its repository or the
 * statuses' `wishlist` either asks the one rule - WishedPuzzle in SQL, UserPuzzleStatuses::isWished() in PHP - or says
 * here why it means the built-in wishlist itself. What the rule does on each surface: WishlistCollectionTest.
 */
final class WishlistReadersAreClassifiedTest extends TestCase
{
    private const string THE_LIST = 'The built-in wishlist itself: its page, its rows, its switch to leave it.';

    private const string THE_HEART = 'Adds to or takes off the built-in wishlist - being on a collection changes nothing about that.';

    private const string ANY_REFERENCE = 'Integrity: every row that points at the puzzle or the player counts.';

    private const array CLASSIFIED = [
        'Component/MultiscanTray.php' => self::THE_HEART,
        'MessageHandler/BackfillRoundPuzzleRevealsHandler.php' => self::ANY_REFERENCE,
        'Query/GetAiExportRows.php' => 'The table as it is - the collections are an export of their own.',
        'Query/GetExportableWishList.php' => self::THE_LIST . ' The collections are sections of their own.',
        'Query/GetImportAddScreen.php' => 'The import writes into the built-in wishlist: "already there" looks at that one only.',
        'Query/GetMyDataPuzzles.php' => self::THE_LIST . ' The collections are next to it in My data.',
        'Query/GetPuzzleMergeReviewQueue.php' => self::ANY_REFERENCE,
        'Query/GetUserPuzzleStatuses.php' => 'Reads both places; UserPuzzleStatuses::isWished() is the rule, $wishlist the built-in list.',
        'Query/GetWishListItems.php' => self::THE_LIST,
        'Query/IsPuzzleInUse.php' => self::ANY_REFERENCE,
        'Query/JustAddedPuzzle.php' => self::ANY_REFERENCE,
        'Query/SearchPuzzle.php' => 'The list picked by name; a collection is picked by its own.',
        'Repository/DataImportRowRepository.php' => 'A re-read import asks whether the very wish its row made is still there.',
        'Services/MultiscanEligibility.php' => self::THE_HEART,
        'Services/PuzzleIntelligence/Group/GroupForwardParity.php' => 'A sample of puzzles to compare predictions on.',
    ];

    /** Templates: the heart and the menu item of the built-in wishlist */
    private const array TEMPLATES = [
        '_puzzle_library_item.html.twig' => 'Somebody else\'s page: the rule is the owner\'s own to see.',
        'components/PuzzleStatusToggles.html.twig' => self::THE_HEART,
        'puzzle/_card_switches.html.twig' => self::THE_HEART,
        'puzzle/_dropdown_removals.html.twig' => self::THE_HEART,
        'puzzle/_wishlist_toggle.html.twig' => self::THE_HEART,
        'wishlist/_dropdown_action.html.twig' => self::THE_HEART,
    ];

    public function testEveryReaderOfTheWishlistAsksTheRuleOrSaysWhyNot(): void
    {
        $unclassified = [];
        $stale = self::CLASSIFIED;

        foreach (self::files(__DIR__ . '/../src', 'php') as $relative => $code) {
            if (str_contains($code, 'wish_list_item') === false && str_contains($code, '->wishlist') === false) {
                continue;
            }

            $code = implode('', array_map(
                static fn (\PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
                \PhpToken::tokenize($code),
            ));

            // The table in a statement or named on its own ('wish_list_item' => …) - not wish_list_item_id and the like
            if (preg_match('/\bwish_list_item\b|\bstatuses->wishlist\b/i', $code) !== 1 || in_array($relative, ['Value/WishedPuzzle.php', 'Results/UserPuzzleStatuses.php'], true)) {
                continue;
            }

            unset($stale[$relative]);

            if (array_key_exists($relative, self::CLASSIFIED) === false) {
                $unclassified[] = $relative;
            }
        }

        sort($unclassified);

        self::assertSame([], $unclassified, 'These files read the built-in wishlist without deciding about a Wishlist collection (docs/features/collections/types-and-look.md "The Wishlist type"). Use WishedPuzzle / UserPuzzleStatuses::isWished(), or classify the file with the reason.');
        self::assertSame([], array_keys($stale), 'These files ask the rule now or no longer read the wishlist - remove them from the list.');
    }

    public function testEveryTemplateAsksTheRuleOrSaysWhyNot(): void
    {
        $readers = [];

        foreach (self::files(__DIR__ . '/../templates', 'twig') as $relative => $code) {
            if (preg_match('/statuses\.wishlist\b/', (string) preg_replace('/\{#.*?#\}/s', '', $code)) === 1) {
                $readers[] = $relative;
            }
        }

        sort($readers);

        self::assertSame(array_keys(self::TEMPLATES), $readers, 'A badge or a text "on your wishlist" asks puzzle_statuses.isWished(); only what adds to or removes from the built-in wishlist reads puzzle_statuses.wishlist.');
    }

    /**
     * @return iterable<string, string> path relative to the directory => content
     */
    private static function files(string $directory, string $extension): iterable
    {
        $root = (string) realpath($directory);

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === $extension) {
                yield substr($file->getPathname(), strlen($root) + 1) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
