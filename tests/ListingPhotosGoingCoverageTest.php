<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every handler that sells or deletes a listing takes its public photos away (docs/features/collections/home-collection/
 * README.md "On a listing"): next to ListingRequestCloser::listingsGoing() it calls ListingPhotosGoing::listingsGoing()
 * (directly, or through MarkPuzzleAsSoldOrSwappedHandler::removeEverywhere()), BEFORE the listing is deleted. A missed
 * call would leave the rows to the foreign key's cascade and the public objects behind for good.
 */
final class ListingPhotosGoingCoverageTest extends TestCase
{
    private const string CLOSER = '/listingRequestCloser->listingsGoing\(/';
    private const string PHOTOS = '/listingPhotosGoing->listingsGoing\(|->removeEverywhere\(/';
    private const string DELETE = '/sellSwapListItemRepository->delete\(/';

    public function testEveryPlaceThatLetsAListingGoTakesItsPhotosToo(): void
    {
        $missing = [];
        $seen = 0;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (preg_match(self::CLOSER, $code) !== 1 && preg_match(self::DELETE, $code) !== 1) {
                continue;
            }

            $seen++;

            if (preg_match(self::PHOTOS, $code) !== 1) {
                $missing[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($missing);

        self::assertGreaterThanOrEqual(5, $seen, 'The scan finds the handlers that let listings go');
        self::assertSame([], $missing, 'These files close listing requests or delete a listing but leave its public photos: call ListingPhotosGoing::listingsGoing() next to ListingRequestCloser::listingsGoing(), before the delete.');
    }

    /**
     * A chat loaded in the same request must not point at a deleted listing: the next flush would fail (a puzzle merge did)
     */
    public function testTheChatsLetGoOfTheListingBeforeItIsDeleted(): void
    {
        $seen = 0;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';

            if (preg_match(self::DELETE, $code, $delete, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $seen++;
            $chats = strpos($code, '$conversation->listingLeft()');
            self::assertNotFalse($chats, $file->getFilename() . ' deletes a listing but its chats still point at it: call Conversation::listingLeft() for ConversationRepository::findAllByListItems() before.');
            self::assertLessThan($delete[0][1], $chats, $file->getFilename() . ': the chats let go before the listing is deleted.');
        }

        self::assertGreaterThanOrEqual(4, $seen);
    }

    public function testThePhotosGoBeforeTheListingIsDeleted(): void
    {
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (preg_match(self::DELETE, $code, $delete, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            if (preg_match('/listingPhotosGoing->listingsGoing\(/', $code, $photos, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            self::assertLessThan($delete[0][1], $photos[0][1], $file->getFilename() . ': the photos go before the listing is deleted.');
        }
    }
}
