<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every window from the bottom goes on in its own white behind the iPhone app's glass menu (DESIGN.md "The Window Rule",
 * the mixin `sheet-behind-the-menu` in assets/styles/_window.scss). A Bootstrap window has it by itself; a sheet of another
 * kind includes the mixin with the selector that says it is open. Without it the strip under the menu can stay grey.
 */
final class BottomSheetEdgeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /** A sheet from the bottom: the shared shadow, or 14px and more round at the top only */
    private const string SHEET = '/box-shadow:\s*\$shadow-sheet|border-radius:\s*(1rem|1\.\d+rem|1[4-9]px|[2-9]\dpx|\$window-radius[\w-]*|\$border-radius-lg|var\(--window-corner\))\s+\1\s+0\s+0/';

    /** Not under the menu, or in the browser's top layer where the shared edge cannot say anything */
    private const array WITHOUT = [
        '_league-puzzle-plan.scss' => 'a <dialog>',
        '_native-app.scss' => 'the frame of _window.scss with the keyboard up',
        '_result-picture.scss' => 'the picture editor covers the menu (NativePathConfiguration)',
        '_xp-recap.scss' => 'a dark card that floats over the page, which is not dimmed',
        'compete.scss' => 'the compete page has its own full screen',
        'online_rounds.scss' => 'the stage has its own full screen',
        'participants_sheet/_round.scss' => 'a <dialog>',
    ];

    public function testEverySheetFromTheBottomSaysWhenItIsOpen(): void
    {
        $sheets = [];
        $missing = [];

        foreach (new Finder()->files()->in(self::ROOT . '/assets/styles')->name('*.scss')->sortByName() as $file) {
            if (preg_match(self::SHEET, $file->getContents()) !== 1) {
                continue;
            }

            $sheets[] = $file->getRelativePathname();

            if (!str_contains($file->getContents(), '@include sheet-behind-the-menu(') && !array_key_exists($file->getRelativePathname(), self::WITHOUT)) {
                $missing[] = $file->getRelativePathname();
            }
        }

        self::assertContains('_window.scss', $sheets);
        self::assertContains('_filters.scss', $sheets);
        self::assertSame([], $missing, 'A sheet from the bottom without `@include sheet-behind-the-menu(\'<selector of the open sheet>\')`: behind the iPhone app\'s menu it ends in a grey strip');
    }

    /** What WebKit needs to take the colour of the edge (docs/features/mobile-apps/native-chrome.md "Glass tab bar") */
    public function testTheEdgeStaysABoxWebKitTakesTheColourFrom(): void
    {
        $window = (string) file_get_contents(self::ROOT . '/assets/styles/_window.scss');

        self::assertSame(1, preg_match('/^\.bottom-edge \{(.*?)^\}/ms', $window, $edge));
        self::assertStringContainsString('position: fixed;', $edge[1]);
        self::assertStringContainsString('display: none;', $edge[1]);
        self::assertStringNotContainsString('opacity', $edge[1]);
        self::assertSame(1, preg_match('/ height: (\d+)px;/', $edge[1], $height));
        self::assertSame(1, preg_match('/ bottom: -(\d+)px;/', $edge[1], $below));
        self::assertGreaterThan(10, (int) $height[1], 'WebKit passes over a box of 10px and less');
        self::assertGreaterThanOrEqual(5, (int) $height[1] - (int) $below[1], 'WebKit looks 4px above the bottom edge');

        self::assertStringContainsString(
            '{% if is_ios() and not native_modal_page %}<div class="bottom-edge" aria-hidden="true"></div>{% endif %}',
            (string) file_get_contents(self::ROOT . '/templates/base.html.twig'),
        );
    }
}
