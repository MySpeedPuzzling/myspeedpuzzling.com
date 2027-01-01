<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Whoever writes a seller's offers holds SellerOffersLock (docs/features/multi-box/README.md "Who writes offers"): the
 * database does not see a puzzle offered in two boxes, or alone and in a box. The scan finds everybody who gets hold of
 * the offers; a new one takes the lock or says here why not. That the lock comes first: SellerOffersLockTest.
 */
final class OfferWritersTakeTheLockTest extends TestCase
{
    private const string TOUCHES_OFFERS = '/\bSellSwapListItemRepository\b|\bListingReservation\b|\bOffersLeaveList\b|new SellSwapListItem\(|\b(?:UPDATE|INTO|DELETE FROM)\s+sell_swap_list_item\b|DELETE FROM \' \. SellSwapListItem::class/';

    private const array WITHOUT = [
        'MessageHandler/AskForListingsHandler.php' => self::ONLY_READS,
        'MessageHandler/PublishListingPhotosHandler.php' => 'Writes the photos of an offer, not the offer. It copies files in the object storage meanwhile: a merge would wait for that.',
        'MessageHandler/RecordListingInFeedWhenListed.php' => self::ONLY_READS,
        'MessageHandler/RemoveCollectionItemAtOnceHandler.php' => self::ONLY_READS,
        'MessageHandler/ReportContentHandler.php' => self::ONLY_READS,
        'MessageHandler/StartConversationHandler.php' => self::ONLY_READS,
        'MessageHandler/TellWishlistOffersHandler.php' => self::ONLY_READS,
        'MessageHandler/UndoPuzzleAddedToCollectionHandler.php' => self::ONLY_READS,
        'Services/ListingReservation.php' => self::CALLED_BY_WRITERS,
        'Services/SellSwap/OffersLeaveList.php' => self::CALLED_BY_WRITERS,
    ];

    private const string ONLY_READS = 'Asks about an offer or copies from it, never changes one.';

    private const string CALLED_BY_WRITERS = 'Does the work of handlers that hold the lock; they are scanned themselves.';

    public function testEveryWriterOfOffersTakesTheSellersLock(): void
    {
        $root = (string) realpath(__DIR__ . '/../src');
        $without = [];
        $with = 0;

        foreach (['MessageHandler', 'Services', 'ConsoleCommands', 'EventSubscriber', 'Component'] as $directory) {
            if (is_dir($root . '/' . $directory) === false) {
                continue;
            }

            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $code = implode('', array_map(
                    static fn (\PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
                    \PhpToken::tokenize((string) file_get_contents($file->getPathname())),
                ));

                if (preg_match(self::TOUCHES_OFFERS, $code) !== 1) {
                    continue;
                }

                if (preg_match('/sellerOffersLock->lock\(/', $code) === 1) {
                    $with++;
                } else {
                    $without[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($without);

        self::assertGreaterThan(15, $with, 'The scan finds the writers');
        self::assertSame(array_keys(self::WITHOUT), $without, 'Take SellerOffersLock as the first thing, or write here why this one does not need it.');
    }
}
