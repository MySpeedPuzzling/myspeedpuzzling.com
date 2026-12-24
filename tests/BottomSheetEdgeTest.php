<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every window from the bottom goes on in its own white behind the iPhone app's glass menu and Safari's bar (DESIGN.md
 * "The Window Rule", the mixin `sheet-behind-the-menu` in assets/styles/_window.scss). A Bootstrap window has it by itself; a sheet of another
 * kind includes the mixin with the selector that says it is open. Without it the strip under the menu can stay grey.
 * Something dark over the whole screen says so too, or the strip under it is as white as a window it was opened from.
 */
final class BottomSheetEdgeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /** A sheet from the bottom: the shared shadow, or 14px and more round at the top only */
    private const string SHEET = '/box-shadow:\s*\$shadow-sheet|border-radius:\s*(1rem|1\.\d+rem|1[4-9]px|[2-9]\dpx|\$window-radius[\w-]*|\$border-radius-lg|var\(--window-corner\))\s+\1\s+0\s+0/';

    /** Not under the menu, or white without it */
    private const array WITHOUT = [
        '_native-app.scss' => 'the frame of _window.scss with the keyboard up',
        '_result-picture.scss' => 'the picture editor covers the menu (NativePathConfiguration)',
        '_xp-recap.scss' => 'a dark card that floats over the page, which is not dimmed',
        '_compete-stage.scss' => 'the menu is there, but the prompt is not dimmed and a small box of its own: WebKit takes its colour by itself (iOS 26.1 and 27.2, 2026-12-24)',
        'compete.scss' => 'the menu is there, but its sheet has the colour of the page, and the strip stays in it (iOS 26.1 and 27.2, 2026-12-24)',
        'online_rounds.scss' => 'the bar of the buttons on the stage, no sheet: the page is not dimmed behind it, and in the iPhone app it floats above the edge',
        'participants_sheet/_round.scss' => 'a <dialog>, but white without it (18 of 18, 2026-12-24)',
    ];

    /** Black over the whole screen: a photo at its full size */
    private const string BLACK = '/background(-color)?:\s*(\$black|#000|rgba\(\$black,\s*0?\.[789]\d*\))\s*;/';
    private const string WHOLE_SCREEN = '/height:\s*100d?vh/';
    private const string BLACK_EDGE = '/> \.bottom-edge \{[^}]*background: \$black;/';

    public function testEverySheetFromTheBottomSaysWhenItIsOpen(): void
    {
        $sheets = [];
        $missing = [];

        foreach (new Finder()->files()->in(self::ROOT . '/assets/styles')->name('*.scss')->sortByName() as $file) {
            if (preg_match(self::SHEET, $file->getContents()) !== 1) {
                continue;
            }

            $sheets[] = $file->getRelativePathname();

            // A <dialog> lies above the page's own edge and has one inside
            if (preg_match('/@include sheet-behind-the-menu\(|> \.bottom-edge \{/', $file->getContents()) !== 1 && !array_key_exists($file->getRelativePathname(), self::WITHOUT)) {
                $missing[] = $file->getRelativePathname();
            }
        }

        self::assertContains('_window.scss', $sheets);
        self::assertContains('_filters.scss', $sheets);
        self::assertSame([], $missing, 'A sheet from the bottom without `@include sheet-behind-the-menu(\'<selector of the open sheet>\')`: behind the iPhone app\'s menu it ends in a grey strip');
    }

    public function testSomethingDarkOverTheWholeScreenIsNeverOverAWhiteStrip(): void
    {
        $dark = [];
        $missing = [];

        foreach (new Finder()->files()->in(self::ROOT . '/assets/styles')->name('*.scss')->sortByName() as $file) {
            $styles = $file->getContents();

            if (preg_match(self::BLACK, $styles) !== 1 || preg_match(self::WHOLE_SCREEN, $styles) !== 1) {
                continue;
            }

            $dark[] = $file->getRelativePathname();

            if (preg_match(self::BLACK_EDGE, $styles) !== 1 && !array_key_exists($file->getRelativePathname(), self::WITHOUT)) {
                $missing[] = $file->getRelativePathname();
            }
        }

        self::assertContains('_home-collection.scss', $dark);
        self::assertSame([], $missing, 'Something black over the whole screen without a black `.bottom-edge`: opened from a window, the strip behind the iPhone app\'s menu stays white under it');

        // The photo viewer's own black comes from lightGallery's style sheet
        self::assertMatchesRegularExpression(
            '/html\.lg-on body > \.bottom-edge \{[^}]*display: block; background: \$black;/',
            (string) file_get_contents(self::ROOT . '/assets/styles/components/_gallery.scss'),
        );
    }

    /** What has a <dialog> of its own: the edge is its last child */
    public function testADialogHasAnEdgeOfItsOwn(): void
    {
        foreach (['_question.html.twig', 'copy_photos/_section.html.twig', 'league_manage/puzzle_plan/_grid.html.twig'] as $template) {
            self::assertMatchesRegularExpression(
                '~<div class="bottom-edge" aria-hidden="true"></div>(\{% endif %\})?\s*</dialog>~',
                (string) file_get_contents(self::ROOT . '/templates/' . $template),
                $template,
            );
        }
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
        self::assertStringContainsString('body:where(:has(.modal .modal.show > .modal-question)) > .bottom-edge {', $window, 'A question inside a window dims the strip with it');
        self::assertGreaterThan(10, (int) $height[1], 'WebKit passes over a box of 10px and less');
        self::assertGreaterThanOrEqual(5, (int) $height[1] - (int) $below[1], 'WebKit looks 4px above the bottom edge');

        self::assertStringContainsString(
            '{% if not is_android() and not native_modal_page %}<div class="bottom-edge" aria-hidden="true"></div>{% endif %}',
            (string) file_get_contents(self::ROOT . '/templates/base.html.twig'),
        );
    }
}
