<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The strips behind the iPhone app's glass bars dim and clear together with the page (assets/native_window_strips.js), and
 * the list of what keeps the dim from before until the online events of February 2027 are over (assets/native_window_dim.js).
 * Whether WebKit follows is seen on a simulator only (docs/features/mobile-apps/native-chrome.md "The strips and the dim");
 * here: the right colour in every frame, and never a box left behind.
 */
final class NativeWindowStripsScriptTest extends TestCase
{
    private const string WHITE = 'rgb(255, 255, 255)';
    private const string DIMMED = 'rgb(128, 128, 128)';
    private const string HALF = 'rgb(191, 191, 191)';

    public function testTheStripsHaveThePagesColourInEveryFrame(): void
    {
        [$opens, $closes, $bar, $windows, $topLayer] = $this->scenarios(['opens', 'closes', 'bar', 'windows', 'topLayer']);

        self::assertSame([
            [self::WHITE, self::WHITE],
            ['rgb(223, 223, 223)', 'rgb(223, 223, 223)'],
            [self::HALF, self::HALF],
            [self::DIMMED, self::DIMMED],
        ], $opens['seen']);
        self::assertTrue($opens['fresh'], 'WebKit looks only when a fixed box comes: the same box with another colour changes nothing');
        self::assertFalse($opens['moving'], 'Nothing runs once the dim stands still');
        self::assertTrue($opens['hidden'], 'A screen reader finds the boxes');

        self::assertSame(['half' => [self::HALF, self::HALF], 'cleared' => [self::WHITE], 'stays' => 500, 'after' => 0, 'staysOnIos27' => 0], $closes, 'Then the page\'s own content is behind the menu again');
        self::assertSame(['rgb(100, 100, 100)', self::DIMMED], $bar['open'], 'A bar at the top of the page (its grey is 200): the strip above goes dark with it');

        self::assertSame([
            'question' => self::DIMMED,
            'fromTheBottom' => self::WHITE,
            'comingIn' => self::HALF,
            'cardTop' => self::DIMMED,
            'card' => self::WHITE,
            'windowOverTheCard' => self::DIMMED,
        ], $windows, 'Behind the menu a window from the bottom goes on in its white, a question leaves the dimmed page there, and a window that comes over a card dims the card there too');

        self::assertSame(['raised' => true, 'top' => 'rgb(64, 64, 64)', 'count' => 2, 'after' => 0], $topLayer, 'A list opened over a <dialog>: the boxes have to be shown after it to lie above it');
    }

    /**
     * The dark look (docs/features/dark-mode.md): the strips were grey above and white below a dark page as soon as a window was
     * open. The page here has the ground 15 21 38 and its window 41 50 76, and the script reads both.
     */
    public function testInTheDarkLookTheStripsHaveThePagesOwnGround(): void
    {
        [$dark] = $this->scenarios(['dark']);
        $page = 'rgb(8, 11, 19)';
        $window = 'rgb(41, 50, 76)';

        self::assertSame([
            'nothing' => [$page, $page],
            'bar' => ['rgb(14, 18, 29)', $page],
            'window' => [$page, $window],
            'comingIn' => [$page, 'rgb(24, 30, 48)'],
            'question' => [$page, $page],
            'questionInside' => ['rgb(4, 5, 10)', 'rgb(21, 25, 38)'],
            'windowOverWindow' => [$page, 'rgb(60, 70, 90)'],
            'seeThrough' => [$page, $page],
            'card' => [$page, $window],
            'organisersMenu' => [$page, $window],
            'scanTray' => [$page, $window],
            'filters' => [$page, $window],
            'list' => [$page, $window],
            'dialog' => [$page, $window],
            'greyPage' => [self::DIMMED, self::DIMMED],
            'lightPageDarkWindow' => [self::DIMMED, self::WHITE],
            'windowOverTheCard' => [$page, $window],
            'closed' => ['rgb(15, 21, 38)'],
            'brightestWhileClosing' => 38,
            'turned' => [[self::DIMMED, self::DIMMED], [$page, $page], [self::DIMMED, self::DIMMED]],
            'stillRunning' => false,
            'nothingOpen' => [false, 0],
        ], $dark);
    }

    public function testASheetInTheMiddleOfAWideWindowLeavesTheDimmedPageBehindTheBar(): void
    {
        [$wide] = $this->scenarios(['wideWindow']);

        self::assertSame(['across' => [self::DIMMED, self::WHITE], 'middle' => [self::DIMMED, self::DIMMED]], $wide, 'An iPad: the strip was white from edge to edge under a sheet of 640 px');
    }

    /** Told in every frame of the fade, and told when it is over: a strip the app goes on painting would lie over the page */
    public function testAnIPadsAppHearsEveryColourOfTheStripAtTheTop(): void
    {
        [$iPad] = $this->scenarios(['anIPadsAppIsTold']);

        self::assertSame(['told' => [self::HALF, self::DIMMED, self::WHITE, '']], $iPad);
    }

    /**
     * The puzzle page's own small bar docks under the app's bar, and an iPad showed the page in the strip above it: WebKit looks
     * at that edge no more once a finger has touched the page
     */
    public function testAnIPadsAppGoesOnInTheColourOfTheBarDockedUnderIt(): void
    {
        [$bar] = $this->scenarios(['dockedBar']);
        $colour = 'rgb(200, 210, 220)';

        self::assertSame([
            'atFirst' => [],
            'docked' => [$colour],
            'windowOpen' => ['rgb(100, 105, 110)'],
            'windowClosed' => [$colour, $colour],
            'photo' => [''],
            'photoClosed' => [$colour],
            'question' => [''],
            'answered' => [$colour],
            'dark' => ['rgb(28, 36, 58)'],
            'away' => [''],
            'photoWithoutTheBar' => [],
            'pageLeft' => ['rgb(28, 36, 58)', ''],
            'boxes' => [0, false],
            'seeThrough' => [],
            'ownSheet' => [],
            'iPhone' => [0, false],
        ], $bar);

        // The names both sides know
        self::assertStringContainsString("'msp:page-bar-changed'", (string) file_get_contents(__DIR__ . '/../assets/controllers/compact_bar_controller.js'));
        self::assertStringContainsString("classList.toggle('is-visible', visible)", (string) file_get_contents(__DIR__ . '/../assets/controllers/compact_bar_controller.js'));
        self::assertStringContainsString('class="compact-bar" data-compact-bar-target="bar"', (string) file_get_contents(__DIR__ . '/../templates/puzzle_detail.html.twig'));
    }

    /**
     * The same above a player's header (slim_header_controller.js), from the first moment in the colour it ends in
     */
    public function testAnIPadsAppGoesOnInTheColourOfAPlayersHeader(): void
    {
        [$row] = $this->scenarios(['playersRow']);
        $dark = 'rgb(28, 36, 58)';

        self::assertSame([
            // Its height is read with the class on: nobody hears that
            'atFirst' => [],
            'docked' => [['rgb(200, 210, 220)'], true],
            'stays' => [],
            'dark' => [$dark],
            'away' => [''],
            'measured' => [],
            'turned' => [''],
            'upright' => [$dark],
            'lowWindow' => [''],
            'highAgain' => [],
            'left' => [''],
            'back' => [$dark],
            'puzzlePage' => ['rgb(1, 2, 3)'],
            'backFromThePuzzle' => [$dark, $dark],
            'leftAtTheTop' => [''],
        ], $row);

        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/_player-header-slim.scss');
        self::assertSame(1, preg_match('/^@keyframes slim-header-arrives \{(.*?)^\}/ms', $styles, $arrives));
        self::assertDoesNotMatchRegularExpression('/background|color/', $arrives[1], 'The app would hear a colour in between');
        self::assertStringContainsString('<div class="player-slim" ', (string) file_get_contents(__DIR__ . '/../templates/components/PlayerHeader.html.twig'));
        self::assertStringNotContainsString('PlayerHeader', (string) file_get_contents(__DIR__ . '/../templates/puzzle_detail.html.twig'), 'One kind of bar on a page');
    }

    /**
     * The feed stood sharp above the chips, up into the status bar
     */
    public function testAnIPadsAppGoesOnInTheColourOfHomesChips(): void
    {
        [$chips] = $this->scenarios(['chipsRow']);
        $dark = 'rgb(15, 21, 38)';

        self::assertSame([
            'atRest' => [[], 'hf-chips-bar'],
            // In per cent: the window's height may still be the old one when a turn is told
            'line' => '0px 0px -99.9% 0px',
            'docked' => [self::WHITE],
            'turned' => [],
            'dark' => [$dark],
            'window' => ['rgb(8, 11, 19)', $dark, $dark],
            'away' => [[''], 'hf-chips-bar'],
            'left' => [[''], 0],
            'back' => [$dark],
            'backAtTheTop' => [''],
            'leftAtTheTop' => [],
            'otherGround' => [],
            'groundOfTheColumn' => [],
            'seeThrough' => [],
            'fullWidth' => [self::WHITE],
            'iPhone' => [0, 'hf-chips-bar'],
        ], $chips);

        $home = (string) file_get_contents(__DIR__ . '/../assets/controllers/home_feed_controller.js');
        self::assertStringContainsString("this.leaveDockedRow = watchDockedRow(this.element.querySelector('.hf-chips-bar'));", $home);
        self::assertStringContainsString("disconnect() {\n        this.leaveDockedRow?.();", $home);

        // The class is for the script alone: the row looks the same with it
        foreach (glob(__DIR__ . '/../assets/styles/{,*/}*.scss', GLOB_BRACE) ?: [] as $file) {
            self::assertDoesNotMatchRegularExpression('/hf-chips-bar[^{};,]*is-docked|(?<!\.ev-month-header)\.is-docked/', (string) file_get_contents($file), $file);
        }
    }

    /**
     * WebKit often sends `resize` before the media query has its new answer, and nothing after it: the thin bar was missing
     */
    public function testATurnedTabletHasItsBarWhicheverComesFirst(): void
    {
        [$turned] = $this->scenarios(['turnedRow']);
        $colour = 'rgb(200, 210, 220)';
        // Before the turn, after the first of the two and the observers' look, after the second and their look
        $turnsThin = [false, false, false, false, true];
        $turnsBack = [true, true, true, false, false];
        $never = array_fill(0, 5, false);
        $wide = ['stuck' => true, 'thin' => $turnsThin, 'height' => '110px', 'bar' => '59px', 'watched' => ['header 0', 'header 59'], 'told' => $colour, 'kept' => false, 'menusClosed' => 0, 'arriving' => false, 'afterwards' => 0];
        $upright = ['stuck' => true, 'thin' => $turnsBack, 'height' => '', 'bar' => '110px', 'watched' => ['start 0'], 'told' => $colour, 'kept' => false, 'menusClosed' => 0, 'arriving' => false, 'afterwards' => 0];

        self::assertSame([
            // The form changes with the query: a menu that stands open closes then, and only then
            'onItsSide' => [array_replace($wide, ['menusClosed' => 1]), array_replace($wide, ['thin' => [false, false, true, true, true]])],
            'upright' => [$upright, array_replace($upright, ['thin' => [true, false, false, false, false]])],
            'atTheTop' => [array_replace($wide, ['stuck' => false, 'thin' => $never, 'height' => '', 'told' => null]), array_replace($upright, ['stuck' => false, 'thin' => $never, 'told' => null])],
            'withAWindow' => [array_replace($wide, ['menusClosed' => 1, 'kept' => true]), array_replace($upright, ['kept' => true])],
            'copy' => [$upright, array_replace($wide, ['menusClosed' => 1]), array_replace($wide, ['menusClosed' => 1])],
        ], $turned);

        // The wide styles are there before the script hears of the turn: stuck upright, the row left the page without its height
        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/_player-header-slim.scss');
        self::assertSame(1, preg_match('/^@media \(min-width: 992px\) \{\n    \.player-slim-start(.*?)^\}/ms', $styles, $wideStyles));
        self::assertStringContainsString('.player-header--slim.is-thin {', $wideStyles[1]);
        self::assertSame(1, substr_count($styles, '.is-stuck'), 'Only the line under a row without tabs, below 992 px');
    }

    /**
     * Above a photo at full size the strip stayed white: it goes dark and light with the viewer, never before or after it
     */
    public function testAnIPadsStripFadesWithAPhotoAtFullSize(): void
    {
        [$photo] = $this->scenarios(['fullSize']);
        $black = 'rgb(0, 0, 0)';
        $bar = 'rgb(28, 36, 58)';
        $half = 'rgb(14, 18, 29)';

        self::assertSame([
            'opens' => [self::WHITE, self::HALF, self::DIMMED, $black],
            'stands' => [[], false],
            'pulled' => ['rgb(102, 102, 102)'],
            'letGo' => [$black],
            'closes' => [self::DIMMED, self::HALF, ''],
            'closed' => [[], false, 0],
            'docked' => [$bar, $half, $black, $half, $bar],
            'window' => [['rgb(64, 64, 64)', $black, 'rgb(64, 64, 64)', self::DIMMED], [self::DIMMED, self::DIMMED]],
            'nearlyBlack' => [''],
            'copy' => ['rgb(8, 8, 8)'],
            'copyClosed' => [''],
            'pageLeft' => ['rgb(8, 8, 8)', ''],
            'question' => [],
            'desk' => [[], false],
            'iPhone' => [false, 0],
        ], $photo);

        // The library's own names: the ground is the container's child
        $library = (string) file_get_contents(__DIR__ . '/../node_modules/lightgallery/lightgallery.es5.js');
        self::assertSame(1, preg_match('~role=\W+dialog\W+n\s+>\W+n\s+<div id=[^<>]+ class=\W+lg-backdrop\W~', $library));
    }

    public function testNoBoxIsEverLeftBehind(): void
    {
        [$leftovers] = $this->scenarios(['leftovers']);

        foreach (['turbo:before-cache', 'turbo:before-render', 'pagehide', 'away', 'closedWhileOpening', 'takenOut'] as $way) {
            self::assertSame([0, false], $leftovers[$way], $way . ': [boxes, still running]');
        }

        self::assertFalse($leftovers['pausedWhileAway'], 'It goes on in the background');
        self::assertSame([self::DIMMED, self::DIMMED], $leftovers['openedAgain'], 'The end of the window before took the next one\'s boxes');
        self::assertSame([1, true, 0], $leftovers['copy'], 'The copy of a page for Back carries the boxes');
    }

    public function testAPhotoOverAWindowKeepsItsBlack(): void
    {
        [$photo] = $this->scenarios(['photo']);
        $facts = ['before' => 2, 'during' => [0, false], 'after' => [self::DIMMED, self::DIMMED]];

        self::assertSame(['viewer' => $facts, 'fullSize' => $facts], $photo, 'The boxes lie above everything: over a photo they would be white');
    }

    public function testWithoutItTheStripsAreAsBefore(): void
    {
        [$without, $fails] = $this->scenarios(['without', 'fails']);

        self::assertSame(['olderIos' => 0, 'android' => 0, 'web' => 0, 'ownSheet' => 0, 'hiddenBar' => 0], $without, 'hiddenBar: a list in a bar that hides is in the page and not drawn');
        self::assertSame(['before' => 2, 'after' => 0, 'moving' => false, 'warned' => true], $fails, 'An error takes the boxes away and stops nothing');
    }

    /**
     * The pages of online events, "End the round" and the desks. Goes after 28 Feb 2027 (docs/TODO.md)
     */
    public function testWhatStaysAsBeforeKeepsItsDim(): void
    {
        [$facts] = $this->scenarios(['asBefore']);

        self::assertSame([
            'atRest' => false,
            'open' => true,
            'strips' => 0,
            'closed' => false,
            'another' => [false, 2],
            'results-desk' => true,
            'after results-desk' => false,
            'participants-sheet' => true,
            'after participants-sheet' => false,
            'ordinary' => [false, 2],
            'online event' => [true, 0],
            'ordinary again' => [false, 2],
        ], $facts);

        // Theirs gets darker with a second window, as it did
        $apps = (string) file_get_contents(__DIR__ . '/../assets/styles/_native-app.scss');
        self::assertSame(3, preg_match_all('/^    (?<selectors>[^\n{}]*(?:backdrop|scrim)[^{}]*) \{\s+opacity: 0;/m', $apps, $once));

        foreach (explode(",\n", implode(",\n", $once['selectors'])) as $selector) {
            self::assertStringStartsWith('&:not(.dim-as-before) ', ltrim($selector));
        }

        self::assertStringContainsString("links_as_before ? ' links-as-before'", (string) file_get_contents(__DIR__ . '/../templates/base.html.twig'));

        foreach (['online_rounds/control' => 'data-online-control-target="endDialog"', 'official_results/_advance_dialog' => 'data-advance-qualified-target="modal"', 'official_results/results_desk' => 'data-controller="results-desk"', 'participants_sheet/page' => 'data-controller="participants-sheet"'] as $template => $mark) {
            self::assertStringContainsString($mark, (string) file_get_contents(__DIR__ . "/../templates/{$template}.html.twig"), 'The list in assets/native_window_dim.js no longer finds it');
        }
    }

    /**
     * What the simulator showed (iOS 26.1 and 27.2, 2026-12-27)
     */
    public function testTheBoxesAreHiddenFromPeopleAndNotFromWebKit(): void
    {
        $window = (string) file_get_contents(__DIR__ . '/../assets/styles/_window.scss');

        self::assertSame(1, preg_match('/^\.window-strips::part\(strip\) \{(.*?)^\}/ms', $window, $box));
        self::assertStringContainsString('position: fixed;', $box[1]);
        self::assertStringContainsString('pointer-events: none;', $box[1]);
        self::assertStringContainsString("popover = 'manual'", (string) file_get_contents(__DIR__ . '/../assets/native_window_strips.js'), 'Under a window or behind a list WebKit does not find them');
        self::assertStringContainsString('    mask: linear-gradient(transparent, transparent);', $box[1]);
        self::assertDoesNotMatchRegularExpression('/opacity|clip-path|visibility|display|background/', $box[1], 'iOS 27.2 passes over a box that is transparent or clipped');
    }

    /**
     * @param list<string> $scenarios
     * @return list<array<string, mixed>>
     */
    private function scenarios(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-window-strips-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
