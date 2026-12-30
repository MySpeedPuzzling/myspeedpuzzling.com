<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The pictures beside a puzzle's main one (docs/features/puzzle-pictures.md) are read for a page through GetPuzzlePictures
 * alone, which gives nothing while the puzzle or its picture is hidden: a photo of the box says the name, the brand and
 * the number of a secret puzzle. So every file under src/ and templates/ whose code (comments aside) names the table, the
 * entity, its repository or the reader is listed here with the reason it may.
 *
 * What it cannot see: what a listed file does. PuzzlePageBoxPictureTest and UnboxedRoundTest look at the pages.
 */
final class PuzzlePicturesReadInOnePlaceTest extends TestCase
{
    private const string NEEDLES = '/\bpuzzle_picture\b|\bPuzzlePicture\b|\b(?:PuzzlePictureRepository|GetPuzzlePictures)\b/';

    private const string WRITE = 'Changes the rows of one puzzle, hands no picture to a page.';

    private const array ALLOWED = [
        'src/Entity/PuzzlePicture.php' => 'The entity.',
        'src/Repository/PuzzlePictureRepository.php' => 'For what changes the pictures.',
        'src/Query/GetPuzzlePictures.php' => 'THE reader: nothing while the puzzle or its picture is hidden.',

        // Readers through it
        'src/Query/GetPuzzleSummary.php' => 'The puzzle page: GetPuzzlePictures::sqlBoxPicture() inside its one statement.',
        'src/Query/GetPuzzleCard.php' => 'The puzzle card, its large picture: GetPuzzlePictures::sqlBoxPicture() inside its one statement.',
        'src/Results/PuzzleCard.php' => 'Reads that column with GetPuzzlePictures::fromJson().',
        'src/Query/GetPuzzleChangeRequests.php' => 'The review of a suggested picture, moderators: GetPuzzlePictures::sqlBoxPicture() inside its statements.',
        'src/Results/PuzzleChangeRequestOverview.php' => 'Reads that column with GetPuzzlePictures::fromJson().',
        'src/Query/IsBoxPhotoMissing.php' => 'Whether the add form asks for the box, yes or no: GetPuzzlePictures::sqlBoxPicture() inside its one statement.',
        'src/Services/PuzzlePictures/BoxPictureToSuggest.php' => '"Suggest a change": mayShow() first, then the box picture of today.',
        'src/Controller/Admin/EditPuzzleController.php' => 'Edit puzzle, moderators: boxPictureForModerators().',
        'src/Controller/Admin/PuzzleMergeRequestDetailController.php' => 'The merge review, moderators: boxPicturePathsForModerators().',
        'src/Controller/Admin/PuzzleHistoryController.php' => 'The history, moderators: which picture is the box picture now.',

        // Writers
        'src/MessageHandler/PutBothPicturesBackHandler.php' => 'Which one it has now, to see that nobody changed it since. ' . self::WRITE,
        'src/Services/PuzzlePictures/PuzzleBoxPicture.php' => self::WRITE,
        'src/Services/PuzzlePictures/MergedPuzzlePictures.php' => 'A merge and its revert: ' . self::WRITE,
        'src/MessageHandler/UseEarlierPictureAsBoxPictureHandler.php' => 'Which one it has now, not to copy it onto itself. ' . self::WRITE,

        // Housekeeping
        'src/Services/OutdatedPuzzleRequests.php' => 'Whether the box picture somebody called wrong is still the puzzle\'s, yes or no.',
        'src/Query/GetStoredFileReferences.php' => 'Which of the given files a row still shows - the clean-ups ask before they delete.',
        'src/Query/IsPuzzleInUse.php' => 'Whether a puzzle has any, yes or no.',
        'src/Query/JustAddedPuzzle.php' => 'Whether a puzzle just added has any, yes or no.',
    ];

    public function testOnlyTheListedFilesReadThePictures(): void
    {
        $unlisted = [];
        $stale = self::ALLOWED;
        $root = (string) realpath(__DIR__ . '/..');

        foreach (['src', 'templates'] as $directory) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (in_array($file->getExtension(), ['php', 'twig'], true) === false || preg_match(self::NEEDLES, self::codeOf($file)) !== 1) {
                    continue;
                }

                $relative = substr($file->getPathname(), strlen($root) + 1);
                unset($stale[$relative]);

                if (array_key_exists($relative, self::ALLOWED) === false) {
                    $unlisted[] = $relative;
                }
            }
        }

        sort($unlisted);

        self::assertSame([], $unlisted, 'These files read the pictures beside a puzzle\'s main one. A page reads them through GetPuzzlePictures, or it gives a secret puzzle away; if the file must, list it here and say why.');
        self::assertSame([], array_keys($stale), 'These files no longer read them - take them off the list.');
    }

    private static function codeOf(\SplFileInfo $file): string
    {
        if ($file->getExtension() === 'twig') {
            return (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($file->getPathname()));
        }

        return php_strip_whitespace($file->getPathname());
    }
}
