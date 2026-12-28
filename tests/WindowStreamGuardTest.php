<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A form that is a window over a page and a page of its own answers with a stream only in the window: Turbo asks for one
 * on every form, and the page answered with a stream stays on its filled-in form (.claude/rules/frontend.md). So in a
 * controller that knows the window, each answer with a stream asks for it - or stands here with its reason.
 */
final class WindowStreamGuardTest extends TestCase
{
    /** The header itself, or the variable a controller keeps it in */
    private const string ASKS_FOR_THE_WINDOW = '/modal-frame|\$(?:isModal|isModalRequest|inModal|inWindow)\b/';

    /** @var array<string, array{int, string}> controller => [how many, why it does not ask in the same condition] */
    private const array OTHERWISE = [
        'Collections/AddPuzzleToCollectionController.php' => [1, 'answersWithStream(): the window, or the one-tap button of a saved result'],
        'DeleteTimeController.php' => [1, 'the window, or Delete in the menu of a row (it says `stay` itself): a button, no filled-in form is left standing'],
        'Gallery/AddToGalleryController.php' => [1, 'inside a condition that asks for the window'],
        'PreviouslyOwned/DeletePreviouslyOwnedEntryController.php' => [1, 'asks for the window in the line above'],
        'SellSwap/MarkAsReservedController.php' => [1, 'a button in the conversation, replaced where it stands'],
        'Wishlist/AddPuzzleToWishListController.php' => [1, 'the page says so itself (context "page"), the switches are replaced where they stand'],
    ];

    public function testOnlyTheWindowGetsAStream(): void
    {
        $directory = __DIR__ . '/../src/Controller';
        $asking = 0;
        $found = [];

        foreach (new Finder()->files()->in($directory)->name('*.php')->sortByName() as $file) {
            $code = $file->getContents();

            if (str_contains($code, "'modal-frame'") === false) {
                continue;
            }

            foreach (explode("\n", $code) as $line) {
                if (str_contains($line, 'getPreferredFormat()') === false) {
                    continue;
                }

                if (preg_match(self::ASKS_FOR_THE_WINDOW, $line) === 1) {
                    $asking++;
                } else {
                    $found[$file->getRelativePathname()] = ($found[$file->getRelativePathname()] ?? 0) + 1;
                }
            }
        }

        self::assertGreaterThan(20, $asking, 'control: the conditions are still found');
        self::assertSame(
            array_map(static fn (array $entry): int => $entry[0], self::OTHERWISE),
            $found,
            "Answer with a stream only when \$request->headers->get('Turbo-Frame') === 'modal-frame', redirect the page",
        );
    }
}
