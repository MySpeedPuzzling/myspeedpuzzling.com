<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * An offer can be of a whole box (docs/features/multi-box/README.md "Offering a whole box"), so `sell_swap_list_item.puzzle_id`
 * is only its first puzzle. Two scans of src, comments aside:
 *
 * - every statement over offers or sales asks OfferedPuzzle which puzzles there are, or its file says here why the first one
 *   (or none) is right - **counted**, so a further statement in a listed file does not slip through;
 * - whoever asks in PHP whether the puzzle of an offer is hidden looks at the first one alone: GetSellSwapListItems::isItsSellersAlone()
 *   knows them all.
 *
 * What the rules do on each surface: BoxOffersAreFoundTest, SecretPuzzleInBoxOfferTest.
 */
final class OfferReadersAreClassifiedTest extends TestCase
{
    private const string BY_ID = 'Reads the offer or sale by its own id and names its first puzzle; the whole box is shown from step 4 on.';

    private const string OWN_ROWS = 'One row per offer of the seller\'s own; the whole box is shown from step 4 on.';

    private const string COUNTS_OFFERS = 'Counts offers or asks whether there is one - of which puzzles does not matter.';

    private const string EVERY_ONE_OF_THEM = 'Reads the other puzzles itself.';

    private const string ASKS_THE_RULE = 'Asks OfferedPuzzle.';

    /** File => how many times it names one of the four tables after FROM, JOIN, INTO or UPDATE, and why that is right */
    private const array CLASSIFIED = [
        'MessageHandler/BackfillFeedEventsHandler.php' => [1, self::COUNTS_OFFERS . ' One row of the feed per offer.'],
        'MessageHandler/DeletePlayerHandler.php' => [1, self::COUNTS_OFFERS . ' Frees what the player had reserved.'],
        'Query/GetAiExportRows.php' => [4, self::EVERY_ONE_OF_THEM . ' None of an offer or sale with a secret one; the box itself as data from step 4 on.'],
        'Query/GetConversations.php' => [3, self::BY_ID],
        'Query/GetEventCollectionPuzzles.php' => [1, self::ASKS_THE_RULE],
        'Query/GetEventOfferChoices.php' => [1, self::OWN_ROWS],
        'Query/GetEventOffers.php' => [3, self::COUNTS_OFFERS],
        'Query/GetEventsWithSellersGoing.php' => [1, self::COUNTS_OFFERS],
        'Query/GetExportablePreviouslyOwned.php' => [1, self::BY_ID],
        'Query/GetExportableSellSwap.php' => [1, self::OWN_ROWS],
        'Query/GetExportableSellSwapEvents.php' => [1, self::OWN_ROWS],
        'Query/GetExportableSoldSwapped.php' => [1, self::OWN_ROWS],
        'Query/GetHomeFeedRows.php' => [4, self::BY_ID . ' A wish: WishedPuzzle::inOffer().'],
        'Query/GetListingRequests.php' => [3, self::EVERY_ONE_OF_THEM . ' What is known of a box: GetOfferedBoxes.'],
        'Query/GetMarketplaceEvents.php' => [1, self::COUNTS_OFFERS],
        'Query/GetMarketplaceEventsHintState.php' => [3, self::COUNTS_OFFERS],
        'Query/GetMarketplaceListings.php' => [4, self::ASKS_THE_RULE . ' The order by difficulty reads the other puzzles itself.'],
        'Query/GetMessages.php' => [1, self::BY_ID],
        'Query/GetNotifications.php' => [1, self::BY_ID],
        'Query/GetOfferedBoxes.php' => [2, self::EVERY_ONE_OF_THEM],
        'Query/GetOrganizationCollectionLoans.php' => [1, self::ASKS_THE_RULE],
        'Query/GetPlayerCard.php' => [1, self::COUNTS_OFFERS],
        'Query/GetPlayersDirectory.php' => [1, self::COUNTS_OFFERS],
        'Query/GetPlayersWithUnreadMessages.php' => [1, self::BY_ID . ' Only whose offer it is; the puzzle named is the chat\'s own.'],
        'Query/GetPreviouslyOwnedPuzzles.php' => [1, self::BY_ID],
        'Query/GetPuzzleCard.php' => [1, self::ASKS_THE_RULE],
        'Query/GetPuzzleIdsForSitemap.php' => [1, self::ASKS_THE_RULE],
        'Query/GetRequestableListings.php' => [1, 'The offer by its own id, a box: GetOfferedBoxes.'],
        'Query/GetSellSwapListItems.php' => [10, self::ASKS_THE_RULE . ' The rows of the list by the seller, one offer by its id, and prices for Google: never a box.'],
        'Query/GetSoldSwappedHistory.php' => [2, self::OWN_ROWS],
        'Query/GetTransactionRatings.php' => [5, self::ASKS_THE_RULE . ' Three read the sale by its people.'],
        'Query/GetUserPuzzleStatuses.php' => [1, self::ASKS_THE_RULE],
        'Query/GetWishlistMarketplaceAvailability.php' => [1, self::ASKS_THE_RULE],
        'Query/SearchPuzzle.php' => [1, self::ASKS_THE_RULE],
    ];

    /** Who asks in PHP whether something of an offer's first puzzle is hidden */
    private const array ASKED_IN_PHP = [
        'Controller/Messaging/ConversationDetailController.php' => self::ITS_OWN_PICTURE,
        'Controller/Rating/RateTransactionController.php' => self::ITS_OWN_PICTURE,
        'Controller/SellSwap/BringListingToEventController.php' => self::ITS_OWN_PICTURE,
        'Controller/SellSwap/MarkAsReservedController.php' => self::ITS_OWN_PICTURE,
        'Controller/SellSwap/RemoveReservationController.php' => self::ITS_OWN_PICTURE,
        'MessageHandler/ChangePuzzleBoxPictureHandler.php' => 'The places of a box in the catalogue, no offer.',
        'MessageHandler/ReleaseHiddenResultHandler.php' => 'A result, no offer.',
        'MessageHandler/SendBorrowRequestEmailHandler.php' => 'A puzzle asked to be lent, no offer.',
        'MessageHandler/SendListingRequestEmailHandler.php' => self::ITS_OWN_PICTURE,
    ];

    private const string ITS_OWN_PICTURE = 'The picture of the very puzzle it shows, not whether the offer may be seen.';

    /** The rules themselves */
    private const array RULES = ['Value/OfferedPuzzle.php', 'Services/SecretPuzzlesOnLists.php'];

    private const string TABLES = '/\b(?:FROM|JOIN|INTO|UPDATE)\s+(?:sell_swap_list_item|sold_swapped_item)(?:_box_puzzle)?\b/i';

    public function testEveryStatementKnowsThatAnOfferCanBeOfAWholeBox(): void
    {
        $found = [];

        foreach (self::code() as $relative => $code) {
            $statements = preg_match_all(self::TABLES, $code);

            if ($statements > 0 && in_array($relative, self::RULES, true) === false) {
                $found[$relative] = $statements;
            }
        }

        ksort($found);

        self::assertSame(
            array_map(static fn (array $classified): int => $classified[0], self::CLASSIFIED),
            $found,
            'An offer can be of a whole box: its other puzzles are in sell_swap_list_item_box_puzzle. Use OfferedPuzzle (and SecretPuzzlesOnLists for who sees it), then write the new number and the reason here.',
        );
    }

    public function testNobodyAsksTheFirstPuzzleAloneWhetherTheOfferIsHidden(): void
    {
        $asking = [];

        foreach (self::code() as $relative => $code) {
            // `$row->puzzle` and `$roundPuzzle->puzzle` are the puzzles of a competition's round
            if (preg_match('/(?<!\$row|\$roundPuzzle)->puzzle->(?:hideUntil|hideImageUntil|isImageHiddenAt|isHiddenAt)\b/', $code) === 1) {
                $asking[] = $relative;
            }
        }

        sort($asking);

        self::assertSame(array_keys(self::ASKED_IN_PHP), $asking, 'Another puzzle of the box can be the hidden one: GetSellSwapListItems::isItsSellersAlone().');
    }

    /**
     * @return iterable<string, string> path relative to src => its code without comments
     */
    private static function code(): iterable
    {
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/sell_swap_list_item|sold_swapped_item|->puzzle->/', $code) !== 1) {
                continue;
            }

            yield substr($file->getPathname(), strlen($root) + 1) => implode('', array_map(
                static fn (\PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
                \PhpToken::tokenize($code),
            ));
        }
    }
}
