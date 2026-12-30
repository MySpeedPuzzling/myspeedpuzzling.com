<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;

/**
 * The photos of a player's copy are private (docs/features/collections/home-collection/README.md "Photos of your
 * copy"): objects under `private/copies/<player>/` that only their owner sees, through presigned URLs CopyPhotoUrls
 * mints for the signed-in player. That holds only while nobody reads the rows or the objects "just this once" for a
 * shared page. So every file under src/ whose code (comments aside) reads the table `copy_photo`, names the entity
 * `CopyPhoto`, its repository, reader or storage, the URL service, or the storage prefix (`private/copies`,
 * `CopyPhotoLimits::STORAGE_PREFIX` / `directoryOf()`) is listed here with the reason it may - and no template outside
 * templates/copy_photos/ asks for the URLs (`own_copy_photos()`): the others include the section.
 *
 * What the test can not see: what a listed file does. The reasons say it, for a review; CopyPhotosPrivacyCanaryTest
 * checks the pages from the outside.
 */
final class CopyPhotosCoverageTest extends TestCase
{
    private const string NEEDLES = '/\bcopy_photo\b|\b(?:CopyPhoto|CopyPhotoRepository|GetOwnCopyPhotos|CopyPhotoStorage|CopyPhotoUrls)\b|private\/copies|STORAGE_PREFIX|directoryOf\(/';

    private const string WRITE = 'Write side of the owner\'s own photo (the acting player\'s id from the signed-in session; somebody else\'s item or photo is "not found") - reads no URL, shows nothing.';
    private const string CONTROLLER = 'Owner-only route of the section (flag + IS_AUTHENTICATED_REMEMBERED; the player is the signed-in one, an item of anybody else is "not found") - answers the section read through CopyPhotoUrls.';
    private const string ROWS = 'Moves the rows of photos with their item (copy, move, two items becoming one, a puzzle merge, "Previously owned") - rows only, the objects stay where they are; nothing is shown.';
    private const string LIFECYCLE = 'Clean-up of objects nobody references any more (account deletion, a removed photo, the daily prune) - deletes, never shows.';

    /** Files that may read the rows or the objects */
    private const array ALLOWED = [
        // The storage
        'Entity/CopyPhoto.php' => 'The entity: one photo of one copy, of one player.',
        // The puzzle page's one-tap switch (docs/features/puzzle-page.md): only whether the player's own item has a photo - then it never goes at one tap
        'Value/BareCollectionItem.php' => 'SELECT fragment: does the viewer\'s own item have any photo, yes or no - never which.',
        'Value/ItemContents.php' => 'the question before the player\'s own item leaves a list: how many photos',
        'Query/GetSelectedItemContents.php' => 'the same for the player\'s own ticked puzzles: how many hold something',
        'MessageHandler/RemoveCollectionItemAtOnceHandler.php' => 'Has the player\'s own item any photo: then it is not taken out at one tap.',
        'MessageHandler/UndoPuzzleAddedToCollectionHandler.php' => 'Has the player\'s own item got a photo since: then the Undo leaves it.',
        'Repository/CopyPhotoRepository.php' => 'Write-side repository: get / getOnItemOf (somebody else\'s photo is "not found"), save, delete, the rows of given items for the writers - never for display.',
        'Value/CopyPhotoLimits.php' => 'The limits and the storage prefix themselves.',
        'Services/OrganizationCollections/OrganizationCollectionHolders.php' => 'Hand-over of an organization\'s collection (organization-collections.md O16): deletes the former holder\'s copy photos of its items through the repository and queues their objects for deletion - reads no path for display.',
        'Entity/ListingPhoto.php' => 'A listing photo may be one of the seller\'s copy photos (S5): names the entity as its own relation, reads no path.',

        // THE reader and THE URLs
        'Query/GetOwnCopyPhotos.php' => 'THE reader of the photo keys: one item, bound to the player id CopyPhotoUrls hands it (the signed-in player) - `WHERE ci.player_id = :playerId`.',
        'Services/CopyPhotos/CopyPhotoUrls.php' => 'THE way a photo reaches a browser: presigned GET URLs (15 min) for the signed-in player\'s own item only - takes no player id (checked below).',
        'Twig/CopyPhotosTwigExtension.php' => 'own_copy_photos(itemId) = CopyPhotoUrls::ofCollectionItem() - the owner\'s own section or null; templates that call it are listed below.',
        'EventSubscriber/CopyPhotoUrlsCacheSubscriber.php' => 'Marks an answer that carries the owner\'s URLs `private, no-store` - reads nothing.',

        // The routes
        'Controller/CopyPhotos/CopyPhotosSectionController.php' => self::CONTROLLER,

        // The writers
        'MessageHandler/AddCopyPhotoHandler.php' => self::WRITE,
        'MessageHandler/RemoveCopyPhotoHandler.php' => self::WRITE,
        'MessageHandler/MoveCopyPhotoHandler.php' => self::WRITE,
        'MessageHandler/CaptionCopyPhotoHandler.php' => self::WRITE,
        'Services/CopyPhotos/CopyPhotoStorage.php' => 'Writes the owner\'s photo and its thumbnail under CopyPhotoLimits::directoryOf(owner) - returns the keys to the handler, never a URL.',
        'Services/CollectionItemRows.php' => self::ROWS,
        'MessageHandler/RemovePuzzleFromSharedCollectionHandler.php' => 'Asks only whether the owner\'s item has a photo - then nobody else takes the puzzle off; the refusal says no reason, no key leaves the handler.',

        'Repository/DataImportRowRepository.php' => 'The photos of the player\'s own import (data-import/photos.md): asks only whether their own item has a photo already - EXISTS, never a key or URL.',

        // The clean-ups
        'MessageHandler/PruneCopyPhotosHandler.php' => self::LIFECYCLE,
        'MessageHandler/DeletePlayerHandler.php' => self::LIFECYCLE,
        'MessageHandler/DeletePlayerStoredFilesHandler.php' => self::LIFECYCLE,
        'Query/GetStoredFileReferences.php' => 'Which of the given keys a row still names (copy_photo among the other tables) - the clean-ups ask it before they delete; returns keys, never shown.',
        'Query/GetExportableCollectionItems.php' => 'The owner-only library export: COUNT(*) of the item\'s photos - a number, never a key or URL.',

        // S5 - "Previously owned" and photos on a listing (docs/features/collections/home-collection/README.md "Selling and swapping", "On a listing")
        'Services/PreviouslyOwned/SoldCopyLeavesHome.php' => self::ROWS . ' The last copy sold: its photo rows are re-pointed to the entry before the items go.',
        'MessageHandler/DeletePreviouslyOwnedPuzzleHandler.php' => self::WRITE . ' Deletes the entry\'s photo rows; their objects after the commit, only when unreferenced.',
        'Query/GetPreviouslyOwnedPuzzles.php' => 'The owner\'s own "Previously owned" list (bound to the signed-in player\'s id by PreviouslyOwnedOfViewer): COUNT(*) of the entry\'s photos - a number, never a key or URL.',
        'Query/GetExportablePreviouslyOwned.php' => 'The owner-only library export: COUNT(*) of the entry\'s photos - a number, never a key or URL.',
        'Services/PreviouslyOwned/PreviouslyOwnedOfViewer.php' => 'The read-only sheet of the signed-in player\'s own entry: its photos through CopyPhotoUrls::ofPreviouslyOwnedPuzzle() - takes no player id.',
        'Services/ListingPhotos/ListingPhotoPicker.php' => '"Show on the listing" on the seller\'s own add / edit listing form: the photos of their own copies through CopyPhotoUrls::ofOwnPuzzle() - takes no player id; the published ones by their public copy.',
        'Repository/ListingPhotoRepository.php' => 'Write-side repository of listing photos: madeFrom() finds the public copies made from given CopyPhoto rows so they go with them - ids only, never a private key or URL.',
        'Services/ListingPhotos/ListingPhotosGoing.php' => 'Deletes public listing copies (listing gone, or the private CopyPhoto they came from deleted - "deleting a photo must go off everywhere") - deletes, never shows.',
        'MessageHandler/PublishListingPhotosHandler.php' => 'D3: the seller ticks their own photo (getOwnedBy, somebody else\'s is "not found") - its object is COPIED to a public key under players/<id>/; the private key itself is never shown or published.',

        // Not a copy's photo, but the same private directory: the picture of a puzzle only its player sees (docs/features/data-import/unlisted-puzzles.md "Added by hand")
        'MessageHandler/AddUnlistedPuzzleHandler.php' => 'Stores the acting player\'s picture of their own unlisted puzzle through CopyPhotoStorage - reads no photo of a copy, never a URL.',
        'Services/Unlisted/UnlistedPuzzlePictures.php' => 'Presigned GET URLs (15 min) for a picture in the signed-in player\'s own directory only (directoryOf) - takes no player id.',

        // Not a copy's photos - the same private/<feature>/<player>/ convention (STORAGE_PREFIX, directoryOf()) for hidden results
        'Value/HiddenResultLimits.php' => 'Hidden results (docs/features/hidden-results.md): the prefix private/hidden-results/ and its keys - never a copy photo; nothing is read or shown.',
        'Services/HiddenResults/HiddenResultPhotoStorage.php' => 'Hidden results: copies the tracker\'s own photos under HiddenResultLimits::directoryOf(tracker) and reads them back for the release - never a copy photo, never a URL.',
        'Services/Sentry/GenericObjectSerializer.php' => 'Keeps the owner\'s captions out of what is sent to Sentry: names the classes whose caption it withholds - reads nothing.',
    ];

    private const string TEMPLATE_NEEDLES = '/own_copy_photos|private\/copies|X-Amz/';

    public function testOnlyTheListedFilesReadThePhotosOfACopy(): void
    {
        $unlisted = [];
        $stale = self::ALLOWED;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || preg_match(self::NEEDLES, self::codeOf($file->getPathname())) !== 1) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            unset($stale[$relative]);

            if (array_key_exists($relative, self::ALLOWED) === false) {
                $unlisted[] = $relative;
            }
        }

        sort($unlisted);

        self::assertSame([], $unlisted, 'These files read the photos of a copy (the table, the entity, its storage or URLs). They are private: only their owner sees them, through CopyPhotoUrls - never in a shared read, a list, a card, the API or a share page. If the file serves the owner alone, list it here and say why.');
        self::assertSame([], array_keys($stale), 'These files no longer read the photos of a copy - remove them from the list.');
    }

    public function testOnlyTheFeaturesOwnTemplatesAskForTheUrls(): void
    {
        $unlisted = [];
        $root = (string) realpath(__DIR__ . '/../templates');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);

            if ($file->getExtension() !== 'twig' || str_starts_with($relative, 'copy_photos/')) {
                continue;
            }

            $withoutComments = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($file->getPathname()));

            if (preg_match(self::TEMPLATE_NEEDLES, $withoutComments) === 1) {
                $unlisted[] = $relative;
            }
        }

        self::assertSame([], $unlisted, 'Include templates/copy_photos/_section.html.twig instead - it renders only the signed-in owner\'s own photos.');
    }

    /**
     * The URL service takes no player id - there is nothing to pass the wrong one into
     */
    public function testTheUrlServiceTakesNoPlayerId(): void
    {
        $reflection = new \ReflectionClass(CopyPhotoUrls::class);
        $public = array_values(array_filter(
            array_map(static fn (\ReflectionMethod $method): string => $method->getName(), $reflection->getMethods(\ReflectionMethod::IS_PUBLIC)),
            static fn (string $name): bool => $name !== '__construct',
        ));

        self::assertSame(['ofCollectionItem', 'ofOwnPuzzle', 'ofPreviouslyOwnedPuzzle', 'hasMinted', 'reset'], $public, 'A new public method is a new way to hand the photos out - decide it here.');

        foreach ($public as $name) {
            foreach ($reflection->getMethod($name)->getParameters() as $parameter) {
                self::assertDoesNotMatchRegularExpression('/player|viewer|user|owner|profile/i', $parameter->getName(), CopyPhotoUrls::class . '::' . $name . '() takes $' . $parameter->getName() . ' - the signed-in player is resolved inside.');
            }
        }
    }

    public function testTheNeedlesCatchWhatTheyShould(): void
    {
        foreach (
            [
                'SELECT path FROM copy_photo WHERE x',
                'LEFT JOIN copy_photo cp ON cp.collection_item_id = ci.id',
                'use SpeedPuzzling\Web\Entity\CopyPhoto;',
                'private CopyPhotoUrls $urls,',
                '$prefix = \'private/copies/\' . $id;',
                'CopyPhotoLimits::directoryOf($playerId)',
                'CopyPhotoLimits::STORAGE_PREFIX',
            ] as $code
        ) {
            self::assertSame(1, preg_match(self::NEEDLES, $code), $code);
        }

        foreach (['new AddCopyPhoto(', 'copy_photos_section', 'CopyPhotoLimits::MAX_PER_ITEM', 'copy_photo_menu'] as $code) {
            self::assertSame(0, preg_match(self::NEEDLES, $code), $code);
        }
    }

    private static function codeOf(string $path): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
