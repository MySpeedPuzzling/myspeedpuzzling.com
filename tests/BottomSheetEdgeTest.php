<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every window from the bottom goes on in its own white behind the iPhone app's glass menu (DESIGN.md "The Window Rule",
 * the mixin `sheet-behind-the-menu` in assets/styles/_window.scss). A Bootstrap window has it by itself; a sheet of another
 * kind includes the mixin with the selector that says it is open. Without it the strip under the menu can stay grey.
 * Something dark over the whole screen says so too, or the strip under it is as white as a window it was opened from.
 */
final class BottomSheetEdgeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /** A sheet from the bottom: the shared shadow, or 14px and more round at the top only */
    private const string SHEET = '/box-shadow:\s*\$shadow-sheet|border-radius:\s*(1rem|1\.\d+rem|1[4-9]px|[2-9]\dpx|\$window-radius[\w-]*|\$border-radius-lg|var\(--window-corner\))\s+\1\s+0\s+0/';

    /** Not under the menu, or in the browser's top layer where the shared edge cannot say anything */
    private const array WITHOUT = [
        '_native-app.scss' => 'the frame of _window.scss with the keyboard up',
        '_result-picture.scss' => 'the picture editor covers the menu (NativePathConfiguration)',
        '_xp-recap.scss' => 'a dark card that floats over the page, which is not dimmed',
        '_compete-stage.scss' => 'the menu is there, but the prompt is not dimmed and a small box of its own: WebKit takes its colour by itself (iOS 26.1 and 27.2, 2026-12-24)',
        'compete.scss' => 'the menu is there, but its sheet has the colour of the page, and the strip stays in it (iOS 26.1 and 27.2, 2026-12-24)',
        'online_rounds.scss' => 'the stage\'s bar with Leave: dark, part of the page, which is not dimmed',
        'participants_sheet/_people.scss' => 'a <dialog> with the strip in itself',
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

            if (!str_contains($file->getContents(), '@include sheet-behind-the-menu(') && !array_key_exists($file->getRelativePathname(), self::WITHOUT)) {
                $missing[] = $file->getRelativePathname();
            }
        }

        self::assertContains('_window.scss', $sheets);
        self::assertContains('_filters.scss', $sheets);
        self::assertSame([], $missing, 'A sheet from the bottom without `@include sheet-behind-the-menu(\'<selector of the open sheet>\')`: behind the iPhone app\'s menu it ends in a grey strip');
    }

    /** One list for both: the strip behind the menu, and what an app that darkens its bars itself counts as a card */
    public function testTheAppsHearOfTheSameSheets(): void
    {
        $styled = [];

        foreach (new Finder()->files()->in(self::ROOT . '/assets/styles')->name('*.scss') as $file) {
            preg_match_all("/@include sheet-behind-the-menu\('([^']+)'\)/", $file->getContents(), $found);
            array_push($styled, ...$found[1]);
        }

        $script = (string) file_get_contents(self::ROOT . '/assets/native_cover.js');
        self::assertSame(1, preg_match('/^export const CARDS = \[(.*?)^\];/ms', $script, $cards));
        preg_match_all("/open: '([^']+)'/", $cards[1], $told);

        self::assertEqualsCanonicalizing($styled, $told[1], 'CARDS in assets/native_cover.js: the sheets of `sheet-behind-the-menu`, word for word, or the app\'s bottom bar lies over the new one');
        // The one with a width of its own
        self::assertStringContainsString("@media (max-width: 767.98px) {\n    @include sheet-behind-the-menu('.multiscan-sheet:not(.d-none)');", (string) file_get_contents(self::ROOT . '/assets/styles/_multiscan.scss'));
        self::assertStringContainsString("{ open: '.multiscan-sheet:not(.d-none)', upTo: '767.98px' }", $cards[1]);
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

        // A <dialog> lies above the page's own edge, so it has one inside
        foreach (['copy_photos/_section', 'league_manage/puzzle_plan/_grid', 'my_fields/_add_form_area', 'online_stage/_leave_dialog'] as $dialog) {
            self::assertMatchesRegularExpression(
                '~<div class="bottom-edge" aria-hidden="true"></div>\{% endif %\}\s*</dialog>~',
                (string) file_get_contents(self::ROOT . "/templates/{$dialog}.html.twig"),
                $dialog,
            );
        }

        self::assertMatchesRegularExpression(
            '/^\.online-stage-leave \{[^}]*\}[^}]*> \.bottom-edge \{\s*display: block;/m',
            (string) file_get_contents(self::ROOT . '/assets/styles/online_rounds.scss'),
        );
    }

    /** DESIGN.md "The Window Rule": a window is as high as what is in it, `data-modal-sheet` (always the whole phone) is an exception */
    public function testAWindowIsAsHighAsWhatIsInIt(): void
    {
        $tall = [];

        foreach (new Finder()->files()->in(self::ROOT . '/templates')->name('*.twig')->contains('data-modal-sheet')->sortByName() as $file) {
            $tall[] = $file->getRelativePathname();
        }

        self::assertSame([], array_values(array_diff($tall, [
            // Opened by a fold line, which stays under the finger
            'unlisted_puzzles/_add_to_catalogue_modal.html.twig',
        ])), 'A window with `data-modal-sheet` covers the whole phone, however little is in it');
    }

    /**
     * In the iPhone app `vh` counts the part behind the glass bars too: a sheet of `88vh` stood with its × under the top bar.
     * The mixin `app-sheet-height` (_window.scss) or a `dvh` line right after it says what is really to be seen
     */
    public function testNoSheetIsMeasuredByTheScreenBehindTheBars(): void
    {
        $lists = [
            '_action-list.scss' => ['75vh'], // a list beside its button, on a wide screen
            '_events-organizer.scss' => ['calc(100vh - 24px)'], // the same
            'players/_card.scss' => ['calc(100vh - 24px)'], // the same
            '_filters.scss' => ['min(34rem, var(--filter-panel-room, 70vh))'], // the same, its script says the room
            '_multiscan.scss' => ['45vh', '40vh'], // a picker's list inside the sheet, which scrolls
        ];
        $wrong = [];
        $checked = [];

        foreach (new Finder()->files()->in(self::ROOT . '/assets/styles')->name('*.scss')->contains('@include sheet-behind-the-menu(')->sortByName() as $file) {
            $name = $file->getRelativePathname();
            $checked[] = $name;
            preg_match_all('/max-height: ([^;\n]*\dvh[^;\n]*);[^\n]*\n([^\n]*)/', $file->getContents(), $heights, PREG_SET_ORDER);

            $sheets = [];

            foreach ($heights as [, $height, $next]) {
                if (preg_match('/max-height: [^;]*\ddvh/', $next) !== 1 && !in_array($height, $lists[$name] ?? [], true)) {
                    $sheets[] = $height;
                }
            }

            // The player card's own is in _sheet.scss, with everything else the apps change on it
            $styles = $name === 'players/_card.scss' ? (string) file_get_contents(self::ROOT . '/assets/styles/_sheet.scss') : $file->getContents();

            // One for every sheet in the file
            if (count($sheets) > substr_count($styles, '@include app-sheet-height(')) {
                $wrong[] = $name . ': ' . implode(', ', $sheets);
            }
        }

        self::assertContains('_multiscan.scss', $checked);
        self::assertContains('players/_card.scss', $checked);
        self::assertSame([], $wrong, 'A sheet from the bottom as high as a share of the whole screen: `@include app-sheet-height(.88)` beside it, or its top is under the iPhone app\'s bar');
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
        self::assertStringContainsString('    background: rgba($modal-content-bg, .01);', $window, 'dialog.modal: a fully transparent one makes the strip behind the iPhone app\'s clock black');
        self::assertMatchesRegularExpression(
            '/^body:has\(> \.window-strips\) \.bottom-edge \{[^}]*\n    mask: linear-gradient\(transparent, transparent\);\n\}/m',
            $window,
            'While native_window_strips.js says the colour the edge is not seen: a white line over a window that still fades',
        );
        self::assertGreaterThan(10, (int) $height[1], 'WebKit passes over a box of 10px and less');
        self::assertGreaterThanOrEqual(5, (int) $height[1] - (int) $below[1], 'WebKit looks 4px above the bottom edge');

        self::assertStringContainsString(
            '{% if is_ios() and not native_modal_page %}<div class="bottom-edge" aria-hidden="true"></div>{% endif %}',
            (string) file_get_contents(self::ROOT . '/templates/base.html.twig'),
        );
    }
}
