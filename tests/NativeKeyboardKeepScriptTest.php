<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The iOS app keeps a composer's field and its button above the keyboard and its accessory bar (device walk 2026-12-12:
 * Post / Save / Answer sat under the bar on a short pushed page) - docs/features/mobile-apps/keyboard.md "Composers
 * under the accessory bar". assets/controllers/native_keyboard_fields_controller.js + assets/native_keyboard_keep.js in
 * jsdom (tests/native-keyboard-keep-harness.mjs: a fake visual viewport, boxes from page positions). Also the comment
 * composer: a tap on Post keeps the field focused, and the posted comment's stream morph keeps that field (real Turbo).
 */
final class NativeKeyboardKeepScriptTest extends TestCase
{
    public function testTheCommentFieldAndPostComeUpAboveTheKeyboard(): void
    {
        $facts = $this->scenario('composer');

        // Field 560-600 on a 675 px page, 362 px left: the field's bottom (Post inside it) to 8 px above the bar
        self::assertSame([246], $facts['scrolls']);
        self::assertSame(313, $facts['roomWithKeyboard'], 'the short page gets the keyboard\'s height to scroll into');
        self::assertSame([246], $facts['scrollsAfterTyping'], 'already in view: typing moves nothing');
        self::assertNull($facts['roomAfterKeyboard'], 'the spacer goes with the keyboard');
    }

    public function testAMarkedFormComesUpWithItsButton(): void
    {
        $facts = $this->scenario('code');

        // The admin pages' second factor: the field 574-618 and its button 634-678 were both under the keyboard
        self::assertSame([], $facts['scrollsWithoutKeyboard']);
        self::assertSame([324], $facts['scrolls'], 'the button ends 8 px above the 362 px that are left');
        self::assertSame(313, $facts['room'], 'the page ends with the form: room to scroll into');
    }

    public function testAPostedCommentPushingTheComposerDownIsFollowed(): void
    {
        $facts = $this->scenario('posted');

        self::assertSame([246, 60], $facts['scrolls'], 'the composer moved 60 px down under the bar: up again');
    }

    public function testAPannedPageIsMeasuredFromWhatIsReallyVisible(): void
    {
        $facts = $this->scenario('posted-panned');

        // The first focus: the field's end (600) to 8 px above the bar (362 left) - not counting iOS' pan twice
        self::assertSame([246], $facts['scrollsOnFocus']);
        self::assertSame([246, 80], $facts['scrolls'], 'the posted comment pushed the composer 80 px under the bar: up again, although offsetTop says 246');
    }

    public function testACommentStreamedInAfterSubmitEndIsFollowedAndNothingFightsIt(): void
    {
        $facts = $this->scenario('posted-late');

        self::assertSame([246, 60], $facts['scrolls'], 'the comment landed after submit-end and pushed the composer 60 px down: up again');
        self::assertSame(0, $facts['scrollIntoViewCalls'], 'the comments controller leaves the iOS app to the keyboard controller');
    }

    public function testTheFieldsTopWinsOverItsButton(): void
    {
        $facts = $this->scenario('answer');
        self::assertIsArray($facts['scrolls']);

        self::assertSame([], $facts['scrolls']['first'], 'field and button above the keyboard: nothing moves');
        self::assertSame([32], $facts['scrolls']['longField'], 'a long field: up only until its top reaches the top of what is left');
    }

    public function testAFieldWithMorePageBelowItAndWebModalsAreLeftAlone(): void
    {
        $facts = $this->scenario('ignored');

        self::assertSame([], $facts['scrolls']);
        self::assertNull($facts['room']);
    }

    public function testASheetIsSizedToWhatIsLeftAndBringsItsFieldUp(): void
    {
        $facts = $this->scenario('sheet');

        self::assertFalse($facts['before']);
        self::assertFalse($facts['focusedWithoutKeyboard'], 'a focus alone (a hardware keyboard) leaves the sheet');
        self::assertTrue($facts['up'], 'the keyboard is up: the sheet takes what is left (_native-app.scss)');
        self::assertSame('362px', $facts['height']);
        self::assertSame('662px', $facts['pageBottom'], 'the white behind the bar starts where the visible part ends on the page');
        self::assertSame([128], $facts['sheetScrolls'], 'the field 120 px under the sheet\'s end comes up inside the sheet, 8 px above it');
        self::assertSame([], $facts['pageScrolls'], 'never the page behind the sheet');
        self::assertSame([-68], $facts['scrollsToAFieldAbove'], 'the next field, no resize: down into view');
        self::assertSame('200px', $facts['listHeight'], 'a picker\'s list ends 8 px above the sheet\'s end');
        self::assertSame([58], $facts['scannerSheetScrolls'], 'the scanner\'s "Puzzle not found" sheet brings its search field up inside its body, 8 px above its end');
        self::assertSame([], $facts['scannerPageScrolls'], 'never the page behind the scanner\'s sheet');
        self::assertSame([273], $facts['personScrolls'], 'a person of the participants sheet: the profile field comes up from behind the keyboard, in one step');
        self::assertSame([373], $facts['personSearchScrolls'], 'and with the room its results ask for');
        self::assertFalse($facts['down'], 'the keyboard is gone: the sheet is as it was');
        self::assertFalse($facts['zoomed']);
        self::assertFalse($facts['cached'], 'never in a copy kept for Back');
    }

    public function testAPostedCommentInAWebModalIsFollowedInsideTheSheet(): void
    {
        $facts = $this->scenario('sheet-posted');

        self::assertSame([], $facts['onFocus'], 'the composer starts in view');
        self::assertSame([68], $facts['sheetScrolls'], 'the stream pushed the composer 60 px under the sheet\'s end: the sheet scrolls it 8 px above it');
        self::assertSame([], $facts['pageScrolls'], 'never the page behind the sheet');
    }

    public function testThePageBehindASheetIsBackInItsPlaceOnceTheKeyboardIsGone(): void
    {
        $facts = $this->scenario('page-behind');

        self::assertSame([], $facts['withKeyboard'], 'never while the keyboard is up: it would fight iOS\'s own scroll');
        self::assertSame([40], $facts['keyboardAway'], 'where it stood before the cursor was in the field');
        self::assertSame([40], $facts['windowClosed'], 'two fields: the place before the first one');
        self::assertSame([], $facts['newRowInView'], 'somebody else moved the page meanwhile: that place stays');
        self::assertSame([], $facts['fieldOfThePage']);

        $android = $this->scenario('page-behind', keep: false);

        self::assertSame([[], [], []], [$android['keyboardAway'], $android['windowClosed'], $android['newRowInView']], 'iOS only');
    }

    public function testAndroidSheetsAreLeftAlone(): void
    {
        $facts = $this->scenario('sheet', keep: false);

        self::assertFalse($facts['up'], 'Android: the WebView shrinks with the keyboard, the sheet with it');
        self::assertSame([], $facts['sheetScrolls']);
        self::assertSame('', $facts['pageBottom']);
    }

    /**
     * The rules the class switches on - without them the flag does nothing
     */
    public function testTheStylesSizeEverySheetWithTheKeyboard(): void
    {
        $styles = file_get_contents(__DIR__ . '/../assets/styles/_native-app.scss');
        self::assertIsString($styles);
        $start = strpos($styles, 'html.native-app.native-keyboard-up {');
        self::assertNotFalse($start);
        $rules = substr($styles, $start);

        self::assertStringContainsString('height: var(--native-viewport-height, 100%)', $rules);
        self::assertStringContainsString('#dynamic-modal-container:has(.modal-sheet-sm-down)', $rules, 'the dvh sheets too');
        self::assertStringContainsString("    .modal,\n    .sheet-person.is-modal {\n        top: var(--native-viewport-top, 0);", $rules, 'and a person of the participants sheet on a phone');
        self::assertStringContainsString('top: var(--native-viewport-page-bottom, 100%)', $rules);
        self::assertMatchesRegularExpression('/\n    \.multiscan-sheet \{[^}]*translateY\(-100%\)/', $rules, 'the scanner\'s own sheets sit on the keyboard (no Bootstrap modal)');
        self::assertStringContainsString('@include only-the-main-button;', $rules);
        self::assertStringContainsString("html.native-app.platform-android.is-typing .multiscan-sheet {\n    @include only-the-main-button;", $styles, 'Skip and Remove step aside on Android too, with the class of assets/phone_bar.js');
    }

    /**
     * The tray bar's pickers open upwards; docked on the keyboard their list reaches the camera, whose layers (video 20,
     * overlay 30, buttons 40) stacked above the bar (9) until the card got a stacking context of its own
     */
    public function testTheTrayBarsListsOpenOverTheCamera(): void
    {
        $styles = file_get_contents(__DIR__ . '/../assets/styles/_multiscan.scss');
        self::assertIsString($styles);

        self::assertMatchesRegularExpression('/\n\.multiscan-scanner \{[^}]*isolation: isolate;/', $styles, 'the camera card keeps its layers under the tray bar');
        self::assertMatchesRegularExpression('/\n\.multiscan-action-bar \{[^}]*z-index: 9;/', $styles, 'the bar itself still stacks with the page');
    }

    public function testAndroidIsLeftToItsShell(): void
    {
        $facts = $this->scenario('composer', keep: false);

        self::assertSame([], $facts['scrolls'], 'without keep (Android: KeyboardFocus) the controller only does the pickers');
        self::assertNull($facts['roomWithKeyboard']);
    }

    public function testAPickersWordsStayOverItAndItsListEndsAboveTheKeyboard(): void
    {
        $facts = $this->scenario('page-picker');

        self::assertSame(['calc(var(--header-height, 0px) + 34px)'], $facts['margins'], 'to the top once, 26 px of it for the words over the field');
        self::assertSame('266px', $facts['listHeight'], '362 px are left, the list starts at 88 and ends 8 px above the keyboard - not the 246 px lower that iOS panned');
        self::assertSame(['calc(var(--header-height, 0px) + 8px)'], $facts['marginsOfAHighField'], 'a high field: the room goes to the list');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWithTheSwitchTheListEndsInsideARowAndBothAppsKeepTheWordsWithAnX(bool $ios): void
    {
        $facts = $this->scenario('page-picker', keep: $ios, fills: true);

        self::assertSame(['calc(var(--header-height, 0px) + 34px)'], $facts['margins']);
        self::assertSame('249px', $facts['listHeight'], 'of 266 px: four rows and a bit less than half of the fifth');
        self::assertSame(['Close'], $facts['closes'], 'one, however often the list is measured');
        self::assertSame(0, $facts['closesOfAHighField'], 'without the words there is no place for it');
        self::assertSame([], $this->scenario('page-picker', keep: $ios)['closes']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testASearchThatWaitsForLettersComesUpWithTheTap(bool $ios): void
    {
        $facts = $this->scenario('awaits-letters', keep: $ios, fills: true);

        self::assertSame(0, $facts['focusedByTheForm'], 'nobody tapped it');
        self::assertSame(['calc(var(--header-height, 0px) + 34px)'], $facts['tapped'], 'with the words over it');
        self::assertSame(0, $facts['closesWithoutAList'], 'nothing to close yet');
        self::assertSame(1, $facts['typed'], 'the letters move nothing');
        self::assertSame(1, $facts['closes']);
        self::assertSame(1, $facts['chosen'], 'a choice moves nothing');

        self::assertSame([], $this->scenario('awaits-letters', keep: $ios)['tapped'], 'without the switch as before');
    }

    public function testAFieldThatWentUpWithoutItsWordsGetsNoXWhenTheKeyboardGetsLower(): void
    {
        $facts = $this->scenario('words-left-out', keep: false);

        self::assertSame(['calc(var(--header-height, 0px) + 8px)'], $facts['margins'], 'it moves once');
        self::assertSame(0, $facts['closes'], 'half of it would stand under the bar');
    }

    public function testTheBrandListOfASmallIPhoneIsShorterInsteadOfUnderTheKeyboard(): void
    {
        self::assertSame('111px', $this->scenario('page-picker', size: [510, 265], help: 58)['listHeight'], 'three rows over their help line');
        self::assertSame('', $this->scenario('page-picker', size: [510, 265], help: 120)['listHeight'], 'not even two rows: its own height');
    }

    public function testAListAnsweredLateComesAboveTheKeyboardAtOnceAndNotWithTheFirstLetter(): void
    {
        $facts = $this->scenario('late-list');

        self::assertSame(0, $facts['whileLoading'], 'field and "loading" fit above the keyboard: nothing moves');
        self::assertSame(1, $facts['answered'], 'the longer list would end under the keyboard: the field goes to the top');
        self::assertSame('292px', $facts['listHeight']);
        self::assertSame(1, $facts['typed'], 'the first letter moves nothing');
        self::assertSame(1, $facts['left'], 'a list of a field that was left moves nothing');
    }

    /**
     * The add form's Collection (a player, 2026-12-23): the page ended soon after the field, and the list stayed under the keyboard.
     *
     * @param array{int, int} $size
     */
    #[TestWith([[700, 362], 323])]
    #[TestWith([[603, 290], 420])]
    public function testAPickerAtTheEndOfAShortPageGetsRoomForItsList(array $size, int $end): void
    {
        [, $seen] = $size;
        /** @var array{before: int, opened: array{field: int, listEnds: int, room: ?int, scrollY: int}, newName: array{field: int, listEnds: int, room: ?int, scrollY: int}, chosen: array{field: int, listEnds: int, room: ?int, scrollY: int}, scrolledBack: array{field: int, listEnds: int, room: ?int, scrollY: int}, again: array{field: int, listEnds: int, room: ?int, scrollY: int}, keyboardGone: array{room: ?int, scrollY: int, jumps: list<array{int, string}>}, left: array{jumps: list<array{int, string}>, room: ?int, scrollY: int}, leftWhileGliding: array{jumps: list<array{int, string}>, scrollY: int}, roomBeforeTheCopy: bool, roomInTheCopy: ?int, notMeasured: array{field: int, listEnds: int, room: ?int, scrollY: int}, enoughPage: ?int} $facts */
        $facts = $this->scenario('end-of-page', size: $size);

        self::assertSame($end, $facts['before'], 'the page is at its end');
        foreach (['opened', 'newName', 'again'] as $moment) {
            self::assertLessThanOrEqual($seen - 8, $facts[$moment]['listEnds'], $moment . ': the whole list ends above the keyboard');
            self::assertGreaterThanOrEqual(8, $facts[$moment]['field'], $moment);
        }

        self::assertSame($facts['newName']['scrollY'], $facts['chosen']['scrollY'], 'a choice moves nothing');
        self::assertLessThan($facts['newName']['room'], $facts['chosen']['room'], 'only what holds the page there is left');
        self::assertNull($facts['scrolledBack']['room']);

        self::assertSame([[$end, 'smooth']], $facts['keyboardGone']['jumps'], 'one glide to the end of the page');
        self::assertSame([null, $end], [$facts['keyboardGone']['room'], $facts['keyboardGone']['scrollY']]);

        self::assertSame([], $facts['left']['jumps'], 'a page that is left does not glide, the next one would go on with it');
        self::assertNotNull($facts['left']['room'], 'and does not jump either');
        self::assertSame(
            [[$end, 'smooth'], [$facts['leftWhileGliding']['scrollY'], 'instant']],
            $facts['leftWhileGliding']['jumps'],
            'a glide that runs already is stopped',
        );

        self::assertTrue($facts['roomBeforeTheCopy']);
        self::assertNull($facts['roomInTheCopy']);
        self::assertNull($facts['notMeasured']['room']);
        self::assertSame($end, $facts['notMeasured']['scrollY'], 'as far as the page goes');
        self::assertNull($facts['enoughPage']);
    }

    public function testAndroidGetsNoRoomForAPicker(): void
    {
        /** @var array{opened: array{room: ?int}} $facts */
        $facts = $this->scenario('end-of-page', keep: false, size: [700, 362]);

        self::assertNull($facts['opened']['room']);
    }

    public function testATextOfSeveralLinesOnAPageIsSeenWhole(): void
    {
        $facts = $this->scenario('text');

        self::assertSame([22], $facts['scrolls'], '14 px under the bar and 8 px of air');
        self::assertSame([], $facts['docked'], 'a bar on the keyboard and a conversation stand there by themselves');
        self::assertSame([], $this->scenario('text', keep: false)['scrolls'], 'Android: its shell moves the field');
    }

    public function testTheLastFieldOfAPageComesUpWhereThePageEndsTooEarly(): void
    {
        $facts = $this->scenario('last-field');

        // At 555-603 of the screen, 362 px are left: its end to 8 px above the bar
        self::assertSame(['scrolls' => [249], 'bottom' => 354, 'room' => 313, 'glides' => [325], 'roomAfter' => null], $facts['last'], 'one move up, one glide back to the end of the page');
        self::assertSame($facts['last'], $facts['wordsNotShown'], 'a sentence that is not shown takes no room');
        self::assertIsArray($facts['words']);
        self::assertSame([[274], 329], [$facts['words']['scrolls'], $facts['words']['bottom']], 'the sentence under it (21 px, 4 px below) comes up with it, in the same move');
        self::assertSame($facts['words'], $facts['lateViewport'], 'the same way is not scrolled twice while the viewport still tells its old place');
        self::assertIsArray($facts['longWords']);
        self::assertSame([[307], 56], [$facts['longWords']['scrolls'], $facts['longWords']['bottom']], 'words longer than what is left: up only until the top of the field reaches the top');

        self::assertIsArray($facts['higher']);
        self::assertSame([[], null], [$facts['higher']['scrolls'], $facts['higher']['room']], 'the page goes on below: WebKit brings the field up');

        foreach (['fixed', 'dialog'] as $notOfThePage) {
            self::assertIsArray($facts[$notOfThePage]);
            self::assertSame([[], null], [$facts[$notOfThePage]['scrolls'], $facts[$notOfThePage]['room']], $notOfThePage . ': the page behind it stays');
        }

        $android = $this->scenario('last-field', keep: false)['last'];
        self::assertIsArray($android);
        self::assertSame([[], null], [$android['scrolls'], $android['room']], 'Android: its shell moves the field');
    }

    public function testOnAndroidAPickerGoesToTheTopAsBefore(): void
    {
        $facts = $this->scenario('page-picker', keep: false);

        self::assertSame(['calc(var(--header-height, 0px) + 8px)'], $facts['margins']);
        self::assertSame('292px', $facts['listHeight']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testATapIntoAFieldWhoseListIsOpenLeavesItOpen(bool $ios): void
    {
        $facts = $this->scenario('open-tap', keep: $ios);

        self::assertSame('open, focus', $facts['openedByTheForm'], 'the puzzle field once a brand is chosen');
        self::assertSame('open, focus', $facts['tapped'], 'the keyboard stays');
        self::assertSame('open, focus', $facts['tappedAgain']);
        self::assertSame('open, focus', $facts['clickAlone'], 'VoiceOver');
        self::assertSame('open, focus, b', $facts['fieldTappedWithAnEntry']);

        self::assertSame('closed, no focus', $facts['besideTheField'], 'the arrow and the edge still close');
        self::assertSame('open, focus', $facts['tappedClosed'], 'a closed one opens with the first tap');
        self::assertSame('closed, no focus', $facts['elsewhere']);
        self::assertSame('closed, focus, b', $facts['rowChosen']);
        self::assertSame('open, focus, b', $facts['entryTapped'], 'a chosen value: the tap opens the list');
        self::assertSame('open, focus', $facts['cross'], 'the × takes the value out');

        self::assertSame($facts['emptyTapped'], $facts['emptyTappedAgain'], 'nothing in the list');
        self::assertSame('open, focus', $facts['loadingTapped']);

        self::assertSame(1, $facts['marked']);
        self::assertSame(0, $facts['markedAfterTheFieldsTap'], 'a marked entry loses its mark');
        self::assertTrue($facts['plainOpen']);
        self::assertFalse($facts['plainTappedAgain'], 'a picker without a text field closes like a select');
    }

    public function testACopyKeptForBackHasNoSpacer(): void
    {
        $facts = $this->scenario('cache');

        self::assertSame(313, $facts['roomBefore']);
        self::assertNull($facts['roomAfter']);
    }

    public function testATapOnPostKeepsTheFieldFocused(): void
    {
        $facts = $this->scenario('post-tap', keep: false);

        self::assertTrue($facts['focusedTapKeepsFocus'], 'the tap does not take the focus off the field (the keyboard stays)');
        self::assertTrue($facts['unfocusedTapUntouched']);
    }

    public function testTheIosAppKeepsTheKeyboardUpOnPostToo(): void
    {
        $facts = $this->scenario('post-tap');

        self::assertTrue($facts['focusedTapKeepsFocus'], 'iOS app: the tap keeps the field focused - the keyboard controller brings the composer back (keyboard.md "After Post")');
        self::assertTrue($facts['unfocusedTapUntouched']);
    }

    public function testThePostedCommentsMorphKeepsTheSameFocusedField(): void
    {
        $facts = $this->scenario('morph');

        self::assertTrue($facts['commentAppended']);
        self::assertTrue($facts['sameField'], 'the morph keeps the composer\'s field node');
        self::assertTrue($facts['stillFocused'], 'focus stays in the composer after posting');
        self::assertTrue($facts['emptied']);
    }

    /**
     * Rows of 44px under 5px of room: a low window's list ends in the middle of one, so that it is seen to go on
     */
    public function testAListInALowWindowEndsInsideARow(): void
    {
        $lists = [
            'three whole rows' => [['room' => 137, 'rows' => 9, 'card' => true], 115],
            'nearly three' => [['room' => 134, 'rows' => 9, 'card' => true], 115],
            'two whole rows on its side' => [['room' => 93, 'rows' => 9, 'card' => true], 71],
            'half a row looks out already' => [['room' => 118, 'rows' => 9, 'card' => false], 118],
            'one row and a little' => [['room' => 52, 'rows' => 9, 'card' => false], 52],
            'one match and most of the card' => [['room' => 93, 'rows' => 1, 'card' => true], 93],
            'all of it fits' => [['room' => 200, 'rows' => 2, 'card' => true], 200],
        ];

        $facts = $this->scenario('list-end', lists: array_column($lists, 0));

        self::assertSame(array_column($lists, 1), $facts['ends']);
    }

    /**
     * @param null|array{int, int} $size the window's height, and what is seen of it above the keyboard
     * @param list<array{room: int, rows: int, card: bool}> $lists
     * @return array<string, mixed>
     */
    private function scenario(string $scenario, bool $keep = true, null|array $size = null, int $help = 0, array $lists = [], bool $fills = false): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-keyboard-keep-harness.mjs']);
        $process->setInput(json_encode(['scenario' => $scenario, 'keep' => $keep, 'size' => $size, 'help' => $help, 'lists' => $lists, 'fills' => $fills], JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
