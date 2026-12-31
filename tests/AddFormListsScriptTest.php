<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * The add form fetches its brand and "Competition / event" lists after the page has drawn (AddFormPickerListsTest for
 * the server side). The add form must never break: what the pickers hold, show and send before the lists arrive, once
 * they are here and when they cannot be had - the real controllers and the real Tom Select in jsdom
 * (tests/add-form-lists-harness.mjs: one node process for the class, each scenario in a fresh window on a virtual clock -
 * ScriptHarnessProcess).
 */
final class AddFormListsScriptTest extends TestCase
{
    private const string RAVENSBURGER = '018d0001-0000-0000-0000-000000000001';
    private const string PUZZLE = '018d0003-0000-0000-0000-000000000001';
    private const string OTHER_PUZZLE = '018d0003-0000-0000-0000-000000000002';
    private const string EVENT = '018d0041-0000-0000-0000-000000000021';
    private const string SERIES = 'series:018d0040-0000-0000-0000-000000000001';
    private const string HARNESS = __DIR__ . '/add-form-lists-harness.mjs';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    /**
     * The cross on the card of the puzzle the form was opened for (docs/features/add-form-change-puzzle.md)
     */
    public function testTheCrossSwapsTheChosenPuzzleForTheEmptyPickers(): void
    {
        $facts = $this->scenario([
            'name' => 'cross',
            'page' => self::cardPage(),
            'cross' => true,
            'pickBrand' => self::RAVENSBURGER,
            'pickPuzzle' => self::PUZZLE,
        ]);

        self::assertIsArray($facts['before']);
        self::assertTrue($facts['before']['cardShown']);
        self::assertFalse($facts['before']['pickersShown']);
        self::assertSame(self::OTHER_PUZZLE, self::field($facts['before'], 'sent', 'puzzle'), 'left alone, the form sends the puzzle on the card');
        self::assertSame([], $facts['before']['fetched'], 'nothing is fetched before the cross');

        self::assertIsArray($facts['after']);
        self::assertFalse($facts['after']['cardShown']);
        self::assertTrue($facts['after']['pickersShown']);
        self::assertTrue($facts['after']['puzzleDisabled'], 'the brand comes first, as on the blank form');
        self::assertSame('', self::field($facts['after'], 'sent', 'brand'));
        self::assertSame('0', $facts['after']['activePieces'], 'the pace warning forgets the card\'s pieces');
        self::assertSame(['/en/add-form-brands.json'], $facts['after']['fetched']);
        self::assertSame(2, $facts['after']['brandOptions']);
        self::assertSame('1:23', $facts['after']['time'], 'what was filled in stays');
        self::assertGreaterThan(0, $facts['puzzleChangeEvents'], 'the live checks hear of it');
        self::assertTrue($facts['brandFocused']);

        self::assertIsArray($facts['picked']);
        self::assertSame(self::RAVENSBURGER, self::field($facts['picked'], 'sent', 'brand'));
        self::assertSame(self::PUZZLE, self::field($facts['picked'], 'sent', 'puzzle'));
        self::assertSame('1:23', $facts['picked']['time']);
    }

    public function testTheCrossWorksBeforeThePickersHaveLoaded(): void
    {
        $facts = $this->scenario(['name' => 'cross-early', 'page' => self::cardPage(), 'crossBeforeTomSelect' => true, 'autocompleteAfterMs' => 500]);

        self::assertIsArray($facts['before']);
        self::assertFalse($facts['before']['cardShown']);
        self::assertTrue($facts['before']['pickersShown']);
        self::assertTrue($facts['before']['puzzleDisabled']);
        self::assertSame('', self::field($facts['before'], 'sent', 'brand'));
    }

    public function testAnotherPuzzleRestoredByTheBrowserIsNeverHiddenBehindTheCard(): void
    {
        $facts = $this->scenario(['name' => 'restored', 'page' => self::cardPage(), 'restoredPuzzle' => self::PUZZLE]);

        self::assertIsArray($facts['before']);
        self::assertFalse($facts['before']['cardShown']);
        self::assertTrue($facts['before']['pickersShown']);
        self::assertSame(self::PUZZLE, self::field($facts['before'], 'sent', 'puzzle'));
    }

    public function testAListHereBeforeTomSelectIsItsStart(): void
    {
        $facts = $this->scenario(['name' => 'early', 'autocompleteAfterMs' => 100]);

        self::assertSame(2, $facts['brandOptionsAtStart']);
        self::assertFalse($facts['spinnerWhileLoading']);
        self::assertSame(['Trefl', 'Ravensburger'], $facts['brandOrder'], 'in the list\'s order');
        self::assertSame(['/en/add-form-brands.json', '/en/add-form-competitions.json'], $facts['fetched'], 'each list fetched once, right away');
    }

    public function testABrandTypedBeforeTheListPicksTheBrandItNames(): void
    {
        $facts = $this->scenario(['name' => 'typed-match', 'brandDelayMs' => 700, 'typeBrand' => 'ravensbur', 'enter' => true, 'waitForListsMs' => 900]);

        self::assertTrue($facts['spinnerWhileLoading']);
        self::assertSame(['+ravensbur'], $facts['rowsWhileLoading']);
        self::assertSame('ravensbur', $facts['brandValueRightAfterEnter'], 'the typed brand is shown at once, as before');
        self::assertSame(self::RAVENSBURGER, $facts['brandValue'], 'not a new brand "ravensbur"');
        self::assertSame('Ravensburger (20)', $facts['brandShown']);
        self::assertFalse($facts['newPuzzleShown']);
        self::assertFalse($facts['spinnerAfter']);
        self::assertSame(self::RAVENSBURGER, self::field($facts, 'sent', 'brand'));
    }

    /**
     * "dtoys" typed and left is D-Toys, not a second one - and never a guess between two
     *
     * @param list<string> $names
     */
    #[DataProvider('provideBrandsTypedWithOtherPunctuation')]
    public function testABrandTypedWithOtherPunctuationIsTheOneThatIsThere(string $typed, array $names, string $expected, bool $organiser = false): void
    {
        $options = array_map(static fn (string $name): array => ['value' => 'id of ' . $name, 'text' => $name, 'name' => $name, 'eanPrefix' => '', 'loose' => SearchText::withoutPunctuation([$name])], $names);
        $facts = $this->scenario(['name' => 'punctuation', 'typeBrand' => $typed, 'blur' => true, 'waitForListsMs' => 900,
            'page' => ['brandSearch' => BrandChoicesBuilder::SEARCH_FIELDS, 'takesSameBrand' => !$organiser], 'brandAnswers' => [['status' => 200, 'body' => ['options' => $options]]]]);

        self::assertSame($expected, $facts['brandValue']);
        self::assertIsArray($facts['rowsWhileLoading']);
        self::assertSame($expected === $typed, in_array('+' . $typed, $facts['rowsWhileLoading'], true), 'offered to add only when it would be added');
    }

    /**
     * "Add as a new brand: Harbour" beside a Harbour Lane added nothing: the longer one was taken, and Harbour could not be added at
     * all. Only a field that is left with half a word in it still takes the one brand that begins so
     *
     * @param list<array<string, mixed>> $choose
     */
    #[DataProvider('provideWaysToLeaveABrandAnotherOneBeginsWith')]
    public function testTheOfferAddsExactlyTheNameItSays(array $choose, string $expected, string $typed = 'Harbour'): void
    {
        $options = [['value' => self::RAVENSBURGER, 'text' => 'Harbour Lane', 'name' => 'Harbour Lane', 'eanPrefix' => '', 'loose' => '']];
        $facts = $this->scenario(['name' => 'offer', 'keysAfterBrand' => true, 'steps' => [['into' => 'brand'], ['keys' => $typed, 'wait' => 350], ...$choose],
            'page' => ['brandSearch' => BrandChoicesBuilder::SEARCH_FIELDS, 'takesSameBrand' => true], 'brandAnswers' => [['status' => 200, 'body' => ['options' => $options]]]]);

        self::assertIsArray($facts['steps']);
        $last = end($facts['steps']);
        self::assertIsArray($last);
        self::assertSame($expected, $last['brand']);
        self::assertSame($expected === $typed, $last['newPuzzleShown'], 'a new brand has no puzzles yet');
    }

    /**
     * @return iterable<string, array{0: list<array<string, mixed>>, 1: string, 2?: string}>
     */
    public static function provideWaysToLeaveABrandAnotherOneBeginsWith(): iterable
    {
        yield 'the offer tapped' => [[['tapOffer' => true]], 'Harbour'];
        yield 'the offer taken with Enter' => [[['press' => 'ArrowDown'], ['press' => 'Enter']], 'Harbour'];
        yield 'the field left' => [[['leave' => true, 'wait' => 200]], 'Harbour Lane'];
        yield 'the field left with Tab' => [[['press' => 'Tab']], 'Harbour Lane'];
        yield 'Enter on the brand itself' => [[['press' => 'Enter']], 'Harbour Lane'];
    }

    /**
     * A brand that is only like the typed one hides nothing, though leaving the field takes the only one that begins so
     */
    public function testABrandThatIsOnlyLikeTheTypedOneKeepsTheOffer(): void
    {
        $facts = $this->scenario(['name' => 'like', 'brandDelayMs' => 0, 'typeBrand' => 'Tref', 'waitForListsMs' => 900, 'page' => ['takesSameBrand' => true]]);

        self::assertSame(['Trefl (10)', '+Tref'], $facts['rowsWhileLoading']);
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2: string, 3?: bool}>
     */
    public static function provideBrandsTypedWithOtherPunctuation(): iterable
    {
        yield 'a hyphen for a space' => ['cobble-hill', ['Trefl', 'Cobble Hill'], 'id of Cobble Hill'];
        yield 'a dot for a hyphen' => ['D.Toys', ['Trefl', 'D-Toys'], 'id of D-Toys'];
        yield 'none for a hyphen' => ['dtoys', ['Trefl', 'D-Toys'], 'id of D-Toys'];
        yield 'an apostrophe left out' => ['petes', ['Trefl', "Pete's"], "id of Pete's"];
        yield 'the exact name before all others' => ['dtoys', ['D-Toys', 'DToys'], 'id of DToys'];
        yield 'two of them' => ['D.Toys', ['D-Toys', 'DToys'], 'D.Toys'];
        yield 'a space left out' => ['cobblehill', ['Trefl', 'Cobble Hill'], 'id of Cobble Hill'];
        yield 'an accent left out' => ['cech', ['Trefl', 'Čech'], 'id of Čech'];
        yield 'two of them and a longer name' => ['cobblehill', ['Cobble Hill', 'Cobble-Hill', 'Cobblehill Deluxe'], 'cobblehill'];
        yield 'the organiser forms only find it' => ['dtoys', ['Trefl', 'D-Toys'], 'dtoys', true];
    }

    /**
     * Leaving the field (createOnBlur) with nothing else going on: the brand it names takes the typed brand's place once
     * the list is here - silently, nothing opened, no focus taken
     */
    public function testABrandLeftBeforeTheListBecomesTheBrandItNames(): void
    {
        $facts = $this->scenario(['name' => 'blur', 'brandDelayMs' => 1500, 'typeBrand' => 'ravensbur', 'blur' => true, 'waitForListsMs' => 1800]);

        self::assertSame('ravensbur', $facts['brandValueRightAfterBlur']);
        self::assertSame(self::RAVENSBURGER, $facts['brandValue']);
        self::assertFalse($facts['newPuzzleShown'], 'an existing brand: its puzzles, no new-puzzle fields');
        self::assertFalse($facts['puzzleOpenAfterList'], 'the puzzle picker is not opened');
    }

    /**
     * The player's input is never changed behind their back (review of #589): once a puzzle name is typed - whether the
     * puzzle exists under the brand or not, whether its brand's puzzles would load or not - or the brand is being typed
     * again, or another field has the focus, the typed brand stays as typed and nothing moves
     *
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInputThatDependsOnTheTypedBrand(): iterable
    {
        $typedPuzzle = ['brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'waitForListsMs' => 1500];

        yield 'a new puzzle typed meanwhile' => [[...$typedPuzzle, 'typePuzzle' => 'My new one'], 'ravensbur', 'My new one'];
        yield 'an existing puzzle name typed meanwhile' => [[...$typedPuzzle, 'typePuzzle' => 'Flower Shop'], 'ravensbur', 'Flower Shop'];
        yield 'its puzzles would answer 500' => [[...$typedPuzzle, 'typePuzzle' => 'My new one', 'puzzleAnswer' => 500], 'ravensbur', 'My new one'];
        yield 'its puzzles would fail' => [[...$typedPuzzle, 'typePuzzle' => 'My new one', 'puzzleAnswer' => 'network'], 'ravensbur', 'My new one'];
        yield 'its puzzles would be slow' => [[...$typedPuzzle, 'typePuzzle' => 'My new one', 'puzzleDelayMs' => 3000], 'ravensbur', 'My new one'];
        yield 'the time is being typed' => [['brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'focusTime' => true, 'waitForListsMs' => 1500], 'ravensbur', ''];
        yield 'the brand is being typed again' => [['brandDelayMs' => 1500, 'typeBrand' => 'ravensbur', 'enter' => true, 'retypeBrand' => 'tre', 'waitForListsMs' => 1500], 'ravensbur', ''];
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('provideInputThatDependsOnTheTypedBrand')]
    public function testInputThatDependsOnTheTypedBrandIsNeverChanged(array $scenario, string $brand, string $puzzle): void
    {
        $facts = $this->scenario(['name' => 'depends', ...$scenario]);

        self::assertSame(['brand' => $brand, 'puzzle' => $puzzle, 'competition' => ''], $facts['sent']);
        self::assertSame(0, $facts['puzzleFetches'], 'no puzzle list fetched for a brand nobody chose');
        self::assertFalse($facts['puzzleOpenAfterList']);

        if (($scenario['focusTime'] ?? false) === true) {
            self::assertSame('time', $facts['activeAfterList'], 'the focus stays where the player is typing');
        }

        if (isset($scenario['retypeBrand'])) {
            self::assertSame('tre', $facts['brandTextAfterList'], 'what is being typed stays');
        }

        if ($puzzle !== '') {
            self::assertTrue($facts['newPuzzleShown']);
        }
    }

    /**
     * A refused save (422) comes back with the brand and the puzzle picked from the list. A big brand's list is longer
     * than what Tom Select draws (50 rows): a puzzle further down stays chosen once the brand's puzzles are fetched
     */
    public function testAPickedPuzzleFarDownABigBrandsListSurvivesARefusedSave(): void
    {
        $puzzles = [];

        for ($i = 1; $i <= 120; $i++) {
            $id = sprintf('018d0003-0000-0000-0000-%012d', $i);
            $puzzles[] = ['value' => $id, 'text' => sprintf('<div>Puzzle %03d</div>', $i), 'name' => sprintf('Puzzle %03d', $i), 'piecesCount' => 1000];
        }

        $picked = $puzzles[99]['value'];
        $facts = $this->scenario([
            'name' => 'refused-big-brand',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => $picked],
            'puzzleResults' => $puzzles,
            'waitForListsMs' => 300,
        ]);

        self::assertSame(1, $facts['puzzleFetches']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => $picked, 'competition' => ''], $facts['sent']);
        self::assertFalse($facts['newPuzzleShown']);
    }

    /**
     * The refused save's page carries the picked puzzle's option (PuzzleAddController): its name is shown at once, not
     * its id, while the brand's list is on its way - and once the list is here (the puzzle far down it) the very same
     * puzzle stays chosen, once, with the list's row
     */
    public function testARefusedSavesPickedPuzzleIsShownByNameBeforeItsBrandsListComes(): void
    {
        $puzzles = [];

        for ($i = 1; $i <= 120; $i++) {
            $id = sprintf('018d0003-0000-0000-0000-%012d', $i);
            $puzzles[] = ['value' => $id, 'text' => sprintf('<div>Puzzle %03d</div>', $i), 'name' => sprintf('Puzzle %03d', $i), 'piecesCount' => 1000];
        }

        $picked = $puzzles[99]['value'];
        $facts = $this->scenario([
            'name' => 'refused-chosen-puzzle-label',
            'page' => [
                'brand' => self::RAVENSBURGER,
                'puzzle' => $picked,
                'chosenPuzzle' => ['value' => $picked, 'text' => '<div>Puzzle 100 <small>(chosen)</small></div>', 'name' => 'Puzzle 100', 'names' => '', 'codes' => '', 'loose' => 'Puzzle 100', 'piecesCount' => 1000],
            ],
            'puzzleResults' => $puzzles,
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 600,
        ]);

        self::assertSame('Puzzle 100 (chosen)', $facts['puzzleShownAtStart'], 'the name from the page, not the id');
        self::assertSame($picked, $facts['puzzleValueAtStart']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => $picked, 'competition' => ''], $facts['sentAtStart']);

        self::assertSame(1, $facts['puzzleFetches']);
        self::assertSame('Puzzle 100', $facts['puzzleShown'], 'the list\'s row once it is here');
        self::assertSame(1, $facts['puzzleItems']);
        self::assertSame(120, $facts['puzzleOptions'], 'the page\'s option is not kept beside the list\'s row');
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => $picked, 'competition' => ''], $facts['sent']);
        self::assertFalse($facts['newPuzzleShown']);
    }

    /**
     * Without the page's option the picked puzzle shows as before (its id until the list comes); when the brand's
     * puzzles cannot be had, the page's option keeps both the value and its name
     */
    public function testWithoutItsBrandsListThePickedPuzzleKeepsItsNameAndValue(): void
    {
        $chosen = ['value' => self::PUZZLE, 'text' => '<div>Flower Shop</div>', 'name' => 'Flower Shop', 'names' => '', 'codes' => '', 'loose' => 'Flower Shop', 'piecesCount' => 500];

        $before = $this->scenario([
            'name' => 'refused-without-option',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE],
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 600,
        ]);

        self::assertSame(self::PUZZLE, $before['puzzleShownAtStart'], 'as before this change');
        self::assertSame('Flower Shop', $before['puzzleShown']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'competition' => ''], $before['sent']);

        $failed = $this->scenario([
            'name' => 'refused-chosen-puzzle-list-fails',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'chosenPuzzle' => $chosen],
            'puzzleAnswer' => 500,
            'waitForListsMs' => 300,
        ]);

        self::assertSame('Flower Shop', $failed['puzzleShown']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'competition' => ''], $failed['sent']);
        self::assertFalse($failed['newPuzzleShown']);
    }

    /**
     * The list comes on its own, a moment after the refused page: the shown puzzle is never taken out and put back (an
     * iPhone drops the tap of a finger that is down just then). The form hears of the puzzle once, with its pieces
     */
    public function testTheListLeavesTheChosenPuzzleAlone(): void
    {
        [$puzzles, $picked] = self::longList();
        $page = ['brand' => self::RAVENSBURGER, 'puzzle' => $picked];
        $list = ['puzzleResults' => $puzzles, 'puzzleDelayMs' => 300, 'waitForListsMs' => 600];

        $picker = $this->watchedPicker([...$list, 'page' => [...$page, 'chosenPuzzle' => $puzzles[99]]]);

        self::assertSame([0, true], [$picker['swaps'], $picker['sameElement']], 'the very same element, untouched');
        self::assertSame(['input ' . $picked, 'change ' . $picked], $picker['heard'], 'never empty for a moment');
        self::assertSame([[1000], 0], [$picker['pieces'], $picker['emptied']]);
        self::assertSame(array_column($puzzles, 'value'), $picker['order'], 'the chosen puzzle at its place in the list');
        self::assertSame([], $picker['list'], 'the list stays closed');

        // Without the page's option its bare id stood there: the list's row gives it its name, the value stays
        $standIn = $this->watchedPicker([...$list, 'page' => $page]);

        self::assertGreaterThan(0, $standIn['swaps']);
        self::assertSame([['input ' . $picked, 'change ' . $picked], [1000], 0], [$standIn['heard'], $standIn['pieces'], $standIn['emptied']]);
        self::assertSame(array_column($puzzles, 'value'), $standIn['order']);
    }

    /**
     * "Yes, it's right" about the time counts for one puzzle, time, day and group. None of them changes when the list comes:
     * the answer stays, whether the refused page came with it or it was given while the list was on its way
     */
    #[DataProvider('provideTimeSaidRight')]
    public function testTheListKeepsTheAnswerAboutTheTime(bool $before, int $asked): void
    {
        [$puzzles, $picked] = self::longList();
        $facts = $this->scenario([
            'name' => 'time-said-right',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => $picked, 'chosenPuzzle' => $puzzles[99], 'timeCheck' => ['confirmed' => $before]],
            'sayTimeRight' => !$before,
            'puzzleResults' => $puzzles,
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 900,
        ]);

        self::assertSame(120, $facts['puzzleOptions']);
        self::assertSame(['confirmed' => 'key-of-this-time', 'judged' => true, 'asked' => $asked], $facts['time']);
    }

    /**
     * @return iterable<string, array{bool, int}>
     */
    public static function provideTimeSaidRight(): iterable
    {
        yield 'the page came with it' => [true, 0];
        yield 'said while the list was on its way' => [false, 1];
    }

    /**
     * A list the player opened before it was here grows and stays open, with the cursor in it. The chosen puzzle stays the
     * first row and the marked one, however far down its brand's list it stands: nothing else gets under the finger or Enter
     */
    public function testAnOpenListGrowsAroundTheChosenPuzzle(): void
    {
        [$puzzles, $picked] = self::longList();
        $list = ['puzzleResults' => $puzzles, 'puzzleDelayMs' => 300, 'waitForListsMs' => 600];
        $page = ['brand' => self::RAVENSBURGER, 'puzzle' => $picked];
        $picker = $this->watchedPicker([...$list, 'page' => [...$page, 'chosenPuzzle' => $puzzles[99]]], 'open');

        self::assertSame(['dropdown_open'], $picker['list'], 'opened once by the player, never closed');
        self::assertSame([$picked, ...array_slice(array_column($puzzles, 'value'), 0, 49)], $picker['rows'], 'the others come under it');
        self::assertSame([$picked, true], [$picker['marked'], $picker['cursorInPuzzle']]);
        self::assertSame([0, true, [1000]], [$picker['swaps'], $picker['sameElement'], $picker['pieces']]);

        // The bare id as well: it gets its name where it stands
        $standIn = $this->watchedPicker([...$list, 'page' => $page], 'open');

        self::assertSame([$picked, 50, $picked, [1000]], [$standIn['marked'], count((array) $standIn['rows']), ((array) $standIn['rows'])[0], $standIn['pieces']]);
    }

    /**
     * A name typed as a new puzzle stays the very same element too, and the new puzzle's fields never close for a moment
     * (somebody may be typing in them). It is still somebody's own words: taken out, it is not left in the list
     */
    public function testTheListLeavesATypedPuzzleAlone(): void
    {
        [$puzzles] = self::longList();
        $list = ['puzzleResults' => $puzzles, 'puzzleDelayMs' => 300, 'waitForListsMs' => 600, 'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one']];
        $inOrder = array_column($puzzles, 'value');

        $facts = $this->scenario([...$list, 'name' => 'typed-puzzle', 'watchPicker' => true, 'takeOutPuzzle' => true]);
        $picker = self::picker($facts);

        self::assertSame([0, true, 0], [$picker['swaps'], $picker['sameElement'], $picker['emptied']], 'the very same element, untouched');
        self::assertSame(['input My new one', 'change My new one'], $picker['heard'], 'never empty for a moment');
        self::assertSame([[null], []], [$picker['pieces'], $picker['list']]);
        self::assertSame([...$inOrder, 'My new one'], $picker['order'], 'after the puzzles of the brand');
        self::assertSame($inOrder, $facts['optionsAfterTakingOut']);

        $saved = $this->scenario([...$list, 'name' => 'typed-puzzle-saved']);

        self::assertSame(['My new one', 'My new one', true], [self::field($saved, 'sent', 'puzzle'), $saved['puzzleShown'], $saved['newPuzzleShown']]);

        $open = self::picker($this->scenario([...$list, 'name' => 'typed-puzzle-open', 'watchPicker' => 'open']));

        self::assertSame([['dropdown_open'], 'My new one', true], [$open['list'], $open['marked'], $open['cursorInPuzzle']]);
        self::assertSame(['My new one', ...array_slice($inOrder, 0, 49)], $open['rows'], 'the others come under it');
        self::assertSame([0, true], [$open['swaps'], $open['sameElement']]);
    }

    /**
     * What the player did with the name while the list was on its way counts: another one typed stays, and a name taken out
     * by its cross does not come back
     */
    #[DataProvider('provideNamesAfterTheCross')]
    public function testTheListKeepsWhatThePlayerMadeOfTheName(string $typed, null|string $shown): void
    {
        $facts = $this->scenario([
            'name' => 'typed-again',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one'],
            'retypePuzzle' => $typed,
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 600,
        ]);

        self::assertSame([$typed, $shown, $typed !== ''], [self::field($facts, 'sent', 'puzzle'), $facts['puzzleShown'], $facts['newPuzzleShown']]);
    }

    /**
     * @return iterable<string, array{string, null|string}>
     */
    public static function provideNamesAfterTheCross(): iterable
    {
        yield 'another name' => ['My newer one', 'My newer one'];
        yield 'nothing' => ['', null];
    }

    /**
     * "Make this result my first try" counts for the puzzle, the time, the day and the group it was given for: neither the
     * list nor a change of anything else takes it back, one of them does
     */
    public function testTheListKeepsTheAnswerAboutTheFirstTry(): void
    {
        [$puzzles, $picked] = self::longList();
        $facts = $this->scenario([
            'name' => 'first-try-moved',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => $picked, 'chosenPuzzle' => $puzzles[99], 'timeCheck' => ['confirmed' => true, 'move' => true]],
            'puzzleResults' => $puzzles,
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 900,
        ]);

        self::assertSame(['afterList' => 'move', 'afterAComment' => 'move', 'afterAnotherTime' => ''], $facts['move']);
    }

    /**
     * The edit form knows its result's puzzle: its name stands there at once, not its bare id until the list is here
     */
    public function testTheEditFormShowsItsPuzzleBeforeTheList(): void
    {
        [$puzzles, $picked] = self::longList();
        $facts = $this->scenario([
            'name' => 'own-puzzle',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => $picked, 'noNewNames' => true, 'ownPuzzle' => ['brand' => self::RAVENSBURGER, 'option' => $puzzles[99]]],
            'watchPicker' => true,
            'puzzleResults' => $puzzles,
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 600,
        ]);
        $picker = self::picker($facts);

        self::assertSame(['Puzzle 100', $picked], [$facts['puzzleShownAtStart'], $facts['puzzleValueAtStart']]);
        self::assertSame([0, true, [1000]], [$picker['swaps'], $picker['sameElement'], $picker['pieces']]);
    }

    /**
     * A puzzle its brand's list does not have is emptied, as it always was
     */
    public function testAPuzzleTheListDoesNotHaveIsEmptied(): void
    {
        $facts = $this->scenario([
            'name' => 'not-in-the-list',
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE],
            'puzzleResults' => [self::puzzle(self::OTHER_PUZZLE, 'Harbor', 1000)],
            'waitForListsMs' => 300,
        ]);

        self::assertSame(['', 1], [self::field($facts, 'sent', 'puzzle'), $facts['puzzleOptions']]);
    }

    /**
     * An option of another value than the field holds (a value the browser restored, a typed new puzzle) changes
     * nothing: the typed name is shown, sent and opens the new-puzzle fields as always
     */
    public function testAChosenPuzzleOptionOfAnotherValueChangesNothing(): void
    {
        $facts = $this->scenario([
            'name' => 'chosen-puzzle-mismatch',
            'page' => [
                'brand' => self::RAVENSBURGER,
                'puzzle' => 'My new one',
                'chosenPuzzle' => ['value' => self::PUZZLE, 'text' => '<div>Flower Shop</div>', 'name' => 'Flower Shop', 'names' => '', 'codes' => '', 'loose' => 'Flower Shop', 'piecesCount' => 500],
            ],
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 600,
        ]);

        self::assertSame('My new one', $facts['puzzleShownAtStart']);
        self::assertSame('My new one', $facts['puzzleShown']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
        self::assertTrue($facts['newPuzzleShown']);
    }

    /**
     * A brand typed before the list, kept because a puzzle was typed meanwhile: "Did you mean Ravensburger?" is offered
     * under the field (the same exact-or-only-prefix rule as `create`). Nothing changes until it is tapped - saved
     * without a tap, the typed brand goes as typed
     */
    public function testAKeptTypedBrandOffersTheBrandItResembles(): void
    {
        $facts = $this->scenario(['name' => 'suggest', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'My new one', 'waitForListsMs' => 1500]);

        self::assertSame('Did you mean Ravensburger?', $facts['suggestion']);
        self::assertSame('Keep “ravensbur”', $facts['suggestionKeep']);
        self::assertTrue($facts['suggestionAfter']);
        self::assertSame(['brand' => 'ravensbur', 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
    }

    /**
     * One tap takes the brand silently: the typed puzzle stays a new puzzle of it, the focus stays where it was, the
     * puzzle picker is not opened
     */
    public function testTheSuggestionTakesTheBrandAndKeepsTheTypedPuzzle(): void
    {
        $facts = $this->scenario(['name' => 'accept', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'My new one', 'focusTime' => true, 'waitForListsMs' => 1500, 'suggestion' => 'accept']);

        self::assertFalse($facts['suggestionAfter']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
        self::assertTrue($facts['newPuzzleShown']);
        self::assertSame('time', $facts['activeAfterSuggestion']);
        self::assertFalse($facts['puzzleOpenAfterSuggestion']);
    }

    /**
     * ...and a typed puzzle name that is exactly a puzzle of that brand (case and spacing aside) becomes that puzzle
     */
    public function testTheSuggestionPicksAnExistingPuzzleOfExactlyTheTypedName(): void
    {
        $facts = $this->scenario(['name' => 'accept-existing', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'flower shop', 'waitForListsMs' => 1500, 'suggestion' => 'accept']);

        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'competition' => ''], $facts['sent']);
        self::assertFalse($facts['newPuzzleShown']);
    }

    /**
     * Two puzzles of the same name under the brand (1000 and 500 pieces are common): the tap keeps the typed new puzzle -
     * the list is there to pick from - also when the pieces filled in would tell them apart
     */
    public function testTheSuggestionNeverGuessesBetweenPuzzlesOfTheSameName(): void
    {
        $twoOfTheSameName = [
            ['value' => '018d0003-0000-0000-0000-0000000000a1', 'text' => '<div>Flower Shop 1000</div>', 'name' => 'Flower Shop', 'piecesCount' => 1000],
            ['value' => '018d0003-0000-0000-0000-0000000000a2', 'text' => '<div>Flower Shop 500</div>', 'name' => 'Flower Shop', 'piecesCount' => 500],
        ];
        $accepted = ['brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'Flower Shop', 'waitForListsMs' => 1500, 'suggestion' => 'accept', 'puzzleResults' => $twoOfTheSameName];

        $facts = $this->scenario(['name' => 'two', ...$accepted]);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => 'Flower Shop', 'competition' => ''], $facts['sent']);
        self::assertTrue($facts['newPuzzleShown']);

        $facts = $this->scenario(['name' => 'two-with-pieces', ...$accepted, 'fillPieces' => '500']);
        self::assertSame('Flower Shop', self::field($facts, 'sent', 'puzzle'));
        self::assertTrue($facts['newPuzzleShown']);
        self::assertSame('500', $facts['piecesValue']);

        // The one puzzle of that name, with its pieces filled in: chosen
        $facts = $this->scenario(['name' => 'one-with-pieces', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'flower shop', 'fillPieces' => '500', 'waitForListsMs' => 1500, 'suggestion' => 'accept']);
        self::assertSame(self::PUZZLE, self::field($facts, 'sent', 'puzzle'));
    }

    /**
     * Exactly the typed name, accents kept: "Flower Shop" is no "Flöwer Shöp"; filled-in pieces that differ keep the
     * typed new puzzle (and its fields) too
     */
    public function testTheSuggestionMatchesTheTypedNameExactly(): void
    {
        $facts = $this->scenario(['name' => 'accents', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'Flower Shop', 'waitForListsMs' => 1500, 'suggestion' => 'accept',
            'puzzleResults' => [['value' => '018d0003-0000-0000-0000-0000000000b1', 'text' => '<div>Flöwer Shöp</div>', 'name' => 'Flöwer Shöp', 'piecesCount' => 1000]]]);
        self::assertSame('Flower Shop', self::field($facts, 'sent', 'puzzle'));

        $facts = $this->scenario(['name' => 'pieces-mismatch', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'flower shop', 'fillPieces' => '750', 'waitForListsMs' => 1500, 'suggestion' => 'accept']);
        self::assertSame('flower shop', self::field($facts, 'sent', 'puzzle'));
        self::assertTrue($facts['newPuzzleShown']);
        self::assertSame('750', $facts['piecesValue']);
    }

    /**
     * A tap with no puzzle typed but new-puzzle fields filled leaves those fields shown
     */
    public function testTheSuggestionKeepsFilledNewPuzzleFieldsShown(): void
    {
        $facts = $this->scenario(['name' => 'pieces-accept', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'fillPieces' => '500', 'waitForListsMs' => 1500, 'suggestion' => 'accept']);

        self::assertSame(self::RAVENSBURGER, $facts['brandValue']);
        self::assertTrue($facts['newPuzzleShown']);
        self::assertSame('500', $facts['piecesValue']);
    }

    /**
     * Typed text is text: "$&" stays "$&" (no replacement pattern), markup is never markup; the box is shown in a polite
     * live region that is in the page, empty, before it; the brand button says what it does
     */
    public function testTheSuggestionIsPlainTextInALiveRegion(): void
    {
        $facts = $this->scenario(['name' => 'dollar', 'brandDelayMs' => 1000, 'typeBrand' => 'rav$&x', 'enter' => true, 'typePuzzle' => 'p', 'waitForListsMs' => 1500,
            'brands' => [['value' => '018d0001-0000-0000-0000-000000000008', 'text' => '<div>Rav$&amp;x Puzzles</div>', 'name' => 'Rav$&x Puzzles', 'eanPrefix' => '']]]);

        self::assertSame('Did you mean Rav$&x Puzzles?', $facts['suggestion']);
        self::assertSame('Keep “rav$&x”', $facts['suggestionKeep']);
        self::assertSame(['role' => 'status', 'live' => 'polite', 'empty' => true], $facts['regionAtStart']);
        self::assertIsString($facts['suggestionHtml']);
        self::assertStringContainsString('aria-label="Use brand Rav$&amp;x Puzzles"', $facts['suggestionHtml']);

        $facts = $this->scenario(['name' => 'markup', 'brandDelayMs' => 1000, 'typeBrand' => '<img src=x onerror=alert(1)>', 'enter' => true, 'typePuzzle' => 'p', 'waitForListsMs' => 1500,
            'brands' => [['value' => '018d0001-0000-0000-0000-000000000009', 'text' => '<div>&lt;img&gt; Co</div>', 'name' => '<img src=x onerror=alert(1)> Co', 'eanPrefix' => '']]]);

        self::assertSame(0, $facts['suggestionElements'], 'the names are text, never markup');
        self::assertSame('Did you mean <img src=x onerror=alert(1)> Co?', $facts['suggestion']);
    }

    /**
     * The event wizard's Puzzles grid hands the brand pickers their brands from an ancestor - its own stand-in for a
     * refused submit's typed brand stays, so the brand and the puzzle are sent
     */
    public function testTheEventWizardKeepsARefusedTypedBrand(): void
    {
        foreach (['Zzyzx', 'ravensbur'] as $brand) {
            $facts = $this->scenario(['name' => 'wizard', 'wizard' => true, 'page' => ['noListUrl' => true, 'brand' => $brand, 'puzzle' => 'My new one'], 'waitForListsMs' => 300]);

            self::assertSame(['brand' => $brand, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent'], $brand);
            self::assertSame(3, $facts['brandOptions'], 'the wizard\'s brands and the stand-in');
        }
    }

    public function testTheSuggestionCanBeDismissed(): void
    {
        $facts = $this->scenario(['name' => 'keep', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'My new one', 'waitForListsMs' => 1500, 'suggestion' => 'keep']);

        self::assertFalse($facts['suggestionAfter']);
        self::assertSame(['brand' => 'ravensbur', 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
    }

    /**
     * A new-puzzle field filled (here the pieces) is input resting on the typed brand: never swapped - the swap would
     * hide what was filled - only offered
     */
    public function testAFilledNewPuzzleFieldKeepsTheTypedBrand(): void
    {
        $facts = $this->scenario(['name' => 'pieces', 'brandDelayMs' => 1000, 'typeBrand' => 'ravensbur', 'enter' => true, 'fillPieces' => '500', 'waitForListsMs' => 1500]);

        self::assertSame('ravensbur', $facts['brandValue']);
        self::assertSame('500', $facts['piecesValue']);
        self::assertTrue($facts['newPuzzleShown']);
        self::assertSame('Did you mean Ravensburger?', $facts['suggestion']);
    }

    /**
     * A refused submit's typed brand is offered the brand it resembles too, once the list is here
     */
    public function testARefusedTypedBrandIsOfferedTheBrandItResembles(): void
    {
        $facts = $this->scenario(['name' => 'refused', 'autocompleteAfterMs' => 200, 'page' => ['brand' => 'ravensbur', 'puzzle' => 'My new one'], 'waitForListsMs' => 300]);

        self::assertSame('Did you mean Ravensburger?', $facts['suggestion']);
        self::assertSame(['brand' => 'ravensbur', 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
    }

    /**
     * The forms with their whole list in the page (add to round, the wizards): a refused submit's typed brand is kept
     * and its puzzle sent - Tom Select dropped the brand before, and with it the puzzle
     */
    public function testAFormWithItsListInThePageKeepsARefusedTypedBrand(): void
    {
        foreach (['Zzyzx', 'ravensbur'] as $brand) {
            $facts = $this->scenario([
                'name' => 'old-path',
                'page' => ['noListUrl' => true, 'brand' => $brand, 'puzzle' => 'My new one', 'embeddedBrands' => [
                    ['value' => self::RAVENSBURGER, 'text' => '<div>Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => ''],
                ]],
                'waitForListsMs' => 300,
            ]);

            self::assertSame(['brand' => $brand, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent'], $brand);
            self::assertTrue($facts['newPuzzleShown']);
        }
    }

    /**
     * The swap happened while the player was not typing anywhere - the time field typed into later gets the keys, the
     * puzzle picker none (it was never focused or opened)
     */
    public function testKeysTypedAfterASwapGoWhereThePlayerTypes(): void
    {
        $steps = $this->typed([['into' => 'brand', 'keys' => 'ravensbur'], ['leave' => true], ['wait' => 3500], ['tap' => 'time'], ['keys' => '45', 'wait' => 400]], ['brandDelayMs' => 3000]);

        self::assertSame(['BODY', 'ravensbur'], [$steps[1]['cursor'], $steps[1]['brand']]);
        self::assertSame(['BODY', 'Ravensburger', false], [$steps[2]['cursor'], $steps[2]['brand'], $steps[2]['puzzleOpen']]);
        self::assertSame(['time', '45', '', false], [$steps[4]['cursor'], $steps[4]['time'], $steps[4]['puzzleText'], $steps[4]['puzzleOpen']]);
    }

    /**
     * A brand typed with Enter before the brand list: the cursor is in Puzzle already, still empty - the swap goes on as
     * before and the brand's puzzles open under the cursor
     */
    public function testASwapUnderTheEmptyPuzzleOpensItsList(): void
    {
        $steps = $this->typed([['into' => 'brand', 'keys' => 'ravensbur'], ['press' => 'Enter'], ['wait' => 3500]], ['brandDelayMs' => 3000]);

        self::assertSame(['puzzle', 'ravensbur', false], [$steps[1]['cursor'], $steps[1]['brand'], $steps[1]['puzzleOpen']]);
        self::assertSame(['puzzle', 'Ravensburger', ['Flower Shop'], false], [$steps[2]['cursor'], $steps[2]['brand'], $steps[2]['rows'], $steps[2]['newPuzzleShown']]);
    }

    public function testAPuzzleBeingTypedKeepsTheTypedBrand(): void
    {
        $steps = $this->typed([['into' => 'brand', 'keys' => 'ravensbur'], ['press' => 'Enter'], ['keys' => 'flower'], ['wait' => 3500]], ['brandDelayMs' => 3000]);

        self::assertSame(['puzzle', 'ravensbur', 'flower', 'Ravensburger'], [$steps[3]['cursor'], $steps[3]['brand'], $steps[3]['puzzleText'], $steps[3]['suggestion']]);
    }

    /**
     * A refused submit's puzzle name stays when its brand's puzzles cannot be had
     */
    public function testARefusedSubmitsPuzzleNameStaysWhenItsBrandsPuzzlesFail(): void
    {
        $facts = $this->scenario([
            'name' => 'puzzles-500',
            'brandDelayMs' => 300,
            'puzzleAnswer' => 500,
            'page' => [
                'brand' => self::RAVENSBURGER,
                'embeddedBrands' => [['value' => self::RAVENSBURGER, 'text' => '<div class="brand">Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => '']],
                'puzzle' => 'My new one',
            ],
            'waitForListsMs' => 500,
        ]);

        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
    }

    /**
     * A body taking longer than the 10 s an answer gets to start is no failure - only a request without any answer is
     */
    public function testASlowBodyIsWaitedFor(): void
    {
        $facts = $this->scenario(['name' => 'slow-body', 'brandAnswers' => [['status' => 200, 'body' => ['options' => [['value' => 'x', 'text' => 'X', 'name' => 'X', 'eanPrefix' => '']]], 'bodyDelayMs' => 11000]], 'waitForListsMs' => 11500]);

        self::assertSame(1, $facts['brandOptions']);
        self::assertFalse($facts['spinnerAfter']);
    }

    /**
     * A barcode found several brands before the list is here: they are offered at once, and the list arriving meanwhile
     * does not break the "which of these?" choice
     */
    public function testAScanFindingSeveralBrandsDoesNotWaitForTheList(): void
    {
        $facts = $this->scenario(['name' => 'scan', 'brandDelayMs' => 2000, 'scanBrands' => [['id' => '018d0001-0000-0000-0000-000000000009', 'name' => 'Scanned One'], ['id' => '018d0001-0000-0000-0000-000000000008', 'name' => 'Scanned Two']], 'waitForListsMs' => 2500]);

        self::assertSame(['Scanned One', 'Scanned Two'], $facts['rowsAfterScan']);
        self::assertSame(['Scanned One', 'Scanned Two'], $facts['brandRowsAfter'], 'still only the scanned brands after the list arrived');
    }

    /**
     * The controllers go away and come back (Turbo, a morph) while the list is on its way or after: the list ends up in
     * the new picker either way
     */
    public function testAReconnectGetsTheListAnyway(): void
    {
        foreach ([['brandDelayMs' => 800, 'reconnectAtMs' => 100, 'waitForListsMs' => 1200], ['brandDelayMs' => 0, 'reconnectAtMs' => 300, 'waitForListsMs' => 300]] as $scenario) {
            $facts = $this->scenario(['name' => 'reconnect', ...$scenario]);

            self::assertSame(2, $facts['brandOptions']);
            self::assertFalse($facts['spinnerAfter']);
        }
    }

    /**
     * Every other form (edit time, add to round, the wizards) embeds its whole list: nothing fetched, a typed name picks
     * its brand at once - as before
     */
    public function testAFormWithItsListInThePageFetchesNothing(): void
    {
        $facts = $this->scenario([
            'name' => 'embedded-list',
            'page' => ['noListUrl' => true, 'embeddedBrands' => [
                ['value' => self::RAVENSBURGER, 'text' => '<div class="brand">Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => ''],
            ]],
            'typeBrand' => 'ravensbur',
            'enter' => true,
        ]);

        self::assertFalse($facts['spinnerWhileLoading']);
        self::assertSame(self::RAVENSBURGER, $facts['brandValueRightAfterEnter']);
        self::assertIsArray($facts['fetched']);
        self::assertNotContains('/en/add-form-brands.json', $facts['fetched']);
    }

    public function testANewBrandTypedBeforeTheListIsANewBrandOnceItIsHere(): void
    {
        $facts = $this->scenario(['name' => 'typed-new', 'brandDelayMs' => 700, 'typeBrand' => 'Zzyzx', 'enter' => true, 'waitForListsMs' => 900]);

        self::assertSame('Zzyzx', $facts['brandValue']);
        self::assertTrue($facts['newPuzzleShown']);
        self::assertSame('Zzyzx', self::field($facts, 'sent', 'brand'));
    }

    public function testWithoutTheListATypedBrandIsSentAsTyped(): void
    {
        // The server finds the brand of a typed name (ManufacturerResolver)
        $facts = $this->scenario(['name' => 'network-typed', 'brandAnswers' => [['network' => true, 'delayMs' => 300]], 'typeBrand' => 'Ravensburger', 'enter' => true, 'waitForListsMs' => 500]);

        self::assertSame('Ravensburger', self::field($facts, 'sent', 'brand'));
        self::assertFalse($facts['spinnerAfter']);
    }

    /**
     * A connection gone quiet: the typed brand is there at once and stays, the request is given up after 10 s - the
     * form is never stuck behind it
     */
    public function testAListThatNeverAnswersHoldsNothingUp(): void
    {
        $facts = $this->scenario(['name' => 'hang', 'brandAnswers' => [['hang' => true]], 'typeBrand' => 'Ravensbur', 'enter' => true, 'afterEnterMs' => 2800, 'waitForListsMs' => 7500]);

        self::assertSame('Ravensbur', $facts['brandValueAfterWait'], 'the typed brand at once');
        self::assertTrue($facts['puzzleEnabledAfterWait']);
        self::assertSame('Ravensbur', $facts['brandValue']);
        self::assertTrue($facts['newPuzzleShown']);
        self::assertFalse($facts['spinnerAfter'], 'the request was given up');
        self::assertSame('Ravensbur', self::field($facts, 'sent', 'brand'));
    }

    /**
     * A refused submit with a typed brand - also a list arriving before Tom Select, also a name resembling an existing
     * brand ("ravensbur"): kept as typed, sent and its new-puzzle fields open, never swapped
     */
    public function testATypedBrandOfARefusedSubmitIsKeptWhateverComesFirst(): void
    {
        foreach ([['brandDelayMs' => 400, 'waitForListsMs' => 700], ['autocompleteAfterMs' => 200, 'waitForListsMs' => 300]] as $timing) {
            foreach (['Zzyzx', 'ravensbur'] as $brand) {
                $facts = $this->scenario(['name' => 'refused', ...$timing, 'page' => ['brand' => $brand, 'puzzle' => 'My new one']]);

                self::assertSame(['brand' => $brand, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent'], $brand);
                self::assertSame($brand, $facts['brandShown']);
                self::assertTrue($facts['newPuzzleShown']);
            }
        }
    }

    /**
     * A refused submit with a typed new brand: kept, sent and its new-puzzle fields open before the list is here
     */
    public function testATypedNewBrandOfARefusedSubmitIsKeptBeforeTheListIsHere(): void
    {
        foreach (['A new one', ''] as $puzzle) {
            $facts = $this->scenario(['name' => 'refused-typed', 'brandDelayMs' => 400, 'page' => ['brand' => 'Zzyzx', 'puzzle' => $puzzle], 'waitForListsMs' => 600]);

            self::assertSame('Zzyzx', $facts['brandShownAtStart']);
            self::assertTrue($facts['newPuzzleShownAtStart']);
            self::assertSame(['brand' => 'Zzyzx', 'puzzle' => $puzzle, 'competition' => ''], $facts['sentEarly']);
            self::assertSame(['brand' => 'Zzyzx', 'puzzle' => $puzzle, 'competition' => ''], $facts['sent']);
        }
    }

    public function testAFailedListIsAskedForAgainWhenThePickerIsOpened(): void
    {
        $facts = $this->scenario([
            'name' => 'fail-retry',
            'brandAnswers' => [['status' => 500, 'body' => null], ['status' => 200, 'body' => ['options' => [['value' => 'x', 'text' => 'X', 'name' => 'X', 'eanPrefix' => '']]]]],
            'focusBrandAgain' => true,
        ]);

        self::assertSame(0, $facts['brandOptions']);
        self::assertSame(1, $facts['brandOptionsAfterRetry']);
        self::assertSame(['/en/add-form-brands.json', '/en/add-form-competitions.json', '/en/add-form-brands.json'], $facts['fetched']);
    }

    public function testTheSignInPageInsteadOfTheListIsNoList(): void
    {
        $facts = $this->scenario(['name' => 'html', 'brandAnswers' => [['status' => 200, 'html' => true]]]);

        self::assertSame(0, $facts['brandOptions']);
        self::assertFalse($facts['spinnerAfter']);
    }

    /**
     * A puzzle given / a refused submit: the page carries the chosen brand - shown and sent from the start, kept (with
     * its puzzle) when the list arrives
     */
    public function testTheChosenBrandIsThereFromTheStartAndStays(): void
    {
        $facts = $this->scenario([
            'name' => 'embedded',
            'brandDelayMs' => 300,
            'page' => [
                'brand' => self::RAVENSBURGER,
                'embeddedBrands' => [['value' => self::RAVENSBURGER, 'text' => '<div class="brand">Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => '']],
                'puzzle' => self::PUZZLE,
            ],
            'waitForListsMs' => 500,
        ]);

        self::assertSame('Ravensburger (20)', $facts['brandShownAtStart']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'competition' => ''], $facts['sentEarly']);
        self::assertSame(2, $facts['brandOptions']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'competition' => ''], $facts['sent']);
        self::assertSame(['Trefl', 'Ravensburger'], $facts['brandOrder'], 'the chosen brand takes its place in the list');
    }

    /**
     * Browser form restore put a brand into the input that the page did not carry: Tom Select keeps the value (it
     * drops a value it has no option for) and shows its name once the list is here
     */
    public function testABrandTheBrowserRestoredIsKept(): void
    {
        $facts = $this->scenario(['name' => 'restored', 'brandDelayMs' => 300, 'restoredBrand' => self::RAVENSBURGER, 'waitForListsMs' => 500]);

        self::assertSame(self::RAVENSBURGER, $facts['brandValueAtStart']);
        self::assertSame(self::RAVENSBURGER, self::field($facts, 'sentEarly', 'brand'));
        self::assertSame('Ravensburger (20)', $facts['brandShown']);
        self::assertSame(self::RAVENSBURGER, self::field($facts, 'sent', 'brand'));
    }

    /**
     * ...and named "Chosen brand" instead of "…" when the list cannot be had
     */
    public function testABrandTheBrowserRestoredIsNamedWhenTheListFails(): void
    {
        $facts = $this->scenario(['name' => 'restored-fails', 'brandAnswers' => [['status' => 500, 'body' => null]], 'restoredBrand' => self::RAVENSBURGER]);

        self::assertSame('Chosen brand', $facts['brandShown']);
        self::assertSame(self::RAVENSBURGER, self::field($facts, 'sent', 'brand'));
    }

    /**
     * Saved without a brand or a puzzle: "This field is required!" stands under the field, so its list stays shut until a
     * tap - open, it covered the words. The cursor is in the field and a screen reader hears the message with it
     */
    public function testARefusedSaveKeepsTheListShutUntilATap(): void
    {
        foreach ([['brand', '', false], ['puzzle', self::RAVENSBURGER, false], ['brand', '', true], ['puzzle', self::RAVENSBURGER, true]] as [$missing, $brand, $unchecked]) {
            $facts = $this->scenario([
                'name' => 'refused-' . $missing,
                'page' => [
                    'brand' => $brand,
                    'embeddedBrands' => [['value' => self::RAVENSBURGER, 'text' => '<div class="brand">Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => '']],
                ],
                'saveRefused' => $missing,
                'unchecked' => $unchecked,
            ]);
            $case = $missing . ($unchecked ? ', the browser checks nothing' : '');

            self::assertSame(['cursor' => true, 'open' => false, 'heard' => 'This field is required!', 'invalid' => 'true'], $facts['refused'], $case);
            $shown = ['toItsField' => true, 'glides' => false, 'block' => 'start', 'cursorBefore' => false];
            self::assertSame($shown, $facts['first'], $case);
            self::assertSame($shown, $facts['scrolled'], $case . ', saved again');
            self::assertSame(1, $facts['sentences'], $case);
            self::assertTrue($facts['openAfterTap'], $case);
            self::assertSame(['', null, 0], $facts['heardAfterChoice'], $case);
        }
    }

    /**
     * A refused form comes back with its puzzle and is scrolled to the mistake below it. Its picker is built empty first: the
     * page held still then moved 46 px off the mistake as soon as the puzzle's picture was in
     */
    public function testAPickerThatIsBuiltHoldsNoPageStill(): void
    {
        $facts = $this->scenario([
            'name' => 'built-above',
            'pickersAbove' => true,
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE],
        ]);

        self::assertSame(self::PUZZLE, $facts['puzzleValueAtStart']);
        self::assertSame(0, $facts['held']);
    }

    /**
     * The chosen brand's puzzles come a moment later, on a slow server seconds later. A puzzle the list does not have (a typed
     * new one) was taken out and put back: Safari made up only for the half in which the picker grew, and the page slid. It is
     * never taken out now
     */
    public function testThePickerKeepsItsHeightWhileTheListOfItsBrandComes(): void
    {
        $facts = $this->scenario([
            'name' => 'list-above',
            'pickersAbove' => true,
            'puzzleDelayMs' => 300,
            'waitForListsMs' => 600,
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one'],
        ]);

        self::assertSame([], $facts['pickerHeights'], 'neither emptied nor filled');
        self::assertTrue($facts['pickerFreed']);
        self::assertSame(0, $facts['heldForTheList'], 'nothing changed');
    }

    /** The chosen puzzle is not in the list that comes: the picker is lower for good, and what is read under it stays all the same */
    public function testAPickerThatEndsEmptyGivesItsHeightBackWithoutAJump(): void
    {
        $facts = $this->scenario([
            'name' => 'list-above-empty',
            'pickersAbove' => true,
            'puzzleDelayMs' => 300,
            'puzzleResults' => [],
            'waitForListsMs' => 600,
            'page' => ['brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE],
        ]);

        self::assertSame([96], $facts['pickerHeights'], 'emptied');
        self::assertTrue($facts['pickerFreed']);
        self::assertSame(1, $facts['heldForTheList'], 'keep_place.js holds the page while the height goes');
    }

    public function testTheEventListArrivesBesideTheChosenEventAndIsKept(): void
    {
        $facts = $this->scenario([
            'name' => 'competition',
            'competitionDelayMs' => 300,
            'openCompetition' => true,
            'page' => [
                'competition' => self::EVENT,
                'embeddedCompetitions' => ['options' => [['value' => self::EVENT, 'text' => '<div>Hilltop Weekend</div>', 'keywords' => 'Hilltop Weekend']]],
            ],
            'waitForListsMs' => 500,
            'pickCompetition' => self::SERIES,
        ]);

        self::assertSame(self::EVENT, self::field($facts, 'sentEarly', 'competition'));
        self::assertSame(self::EVENT, $facts['competitionValue']);
        self::assertSame([self::EVENT, self::SERIES], $facts['competitionOptions']);
        self::assertIsArray($facts['competitionRowsAfter']);
        self::assertCount(2, $facts['competitionRowsAfter'], 'the open list shows the arrived options');
        // Arrived options are offered for good - never dropped like editions fetched by typing
        self::assertSame([self::EVENT, self::SERIES], $facts['competitionOptionsAfterPick']);
        self::assertSame(self::SERIES, self::field($facts, 'sent', 'competition'));
    }

    /**
     * While somebody types, the server's order stays: live, recent past, upcoming - not the one TomSelect gives the words
     */
    public function testTypingKeepsTheServersOrderOfEvents(): void
    {
        $option = static fn (string $value, string $name): array => ['value' => $value, 'text' => $name, 'keywords' => $name];

        $facts = $this->scenario([
            'name' => 'competition-typed',
            'competitionAnswers' => [
                ['status' => 200, 'body' => ['options' => [
                    $option('live', 'The long evening of the big Harbor Cup'),
                    $option('past', 'Autumn in the Harbor'),
                    $option('other', 'Hilltop Weekend'),
                    $option('upcoming', 'Harbor'),
                ], 'optgroups' => []]],
                ['status' => 200, 'body' => [
                    'options' => [[...$option('edition:1', 'Harbor Nights No. 2'), 'optgroup' => 'nights'], [...$option('edition:2', 'Harbor'), 'optgroup' => 'nights']],
                    'optgroups' => [['value' => 'nights', 'label' => 'Harbor Nights']],
                ]],
            ],
            'waitForListsMs' => 500,
            'typeCompetition' => 'harbor',
        ]);

        self::assertSame([
            'The long evening of the big Harbor Cup',
            'Autumn in the Harbor',
            'Harbor',
            // The dates of a series come after the events and series themselves
            'Harbor Nights No. 2',
            'Harbor',
        ], $facts['competitionRowsTyped']);
        self::assertSame('The long evening of the big Harbor Cup', $facts['competitionMarked']);
        self::assertSame('<span><span class="highlight">Harbor</span> Nights</span>', $facts['competitionHeader'], 'one piece in the flex header, else the name falls into columns');
    }

    public function testWithoutTheEventListTheChosenEventStays(): void
    {
        $facts = $this->scenario([
            'name' => 'competition-fails',
            'competitionAnswers' => [['network' => true]],
            'page' => [
                'competition' => self::EVENT,
                'embeddedCompetitions' => ['options' => [['value' => self::EVENT, 'text' => '<div>Hilltop Weekend</div>', 'keywords' => 'Hilltop Weekend']]],
            ],
        ]);

        self::assertSame([self::EVENT], $facts['competitionOptions']);
        self::assertSame(self::EVENT, self::field($facts, 'sent', 'competition'));
    }

    /**
     * The puzzle's name typed right after the brand, its puzzles three seconds away: it stood in Brand and became a new
     * brand (2026-12-28)
     */
    #[DataProvider('provideWaysToChooseABrand')]
    public function testTheNextKeysAfterABrandGoToPuzzle(string $by): void
    {
        [$chosen, $typed, $listed] = $this->typed([['choose' => 'Rav', 'by' => $by], ['keys' => 'flower', 'wait' => 400], ['wait' => 3500]], ['puzzleDelayMs' => 3000]);

        self::assertSame(['puzzle', true, true], [$chosen['cursor'], $chosen['puzzleOpen'], $chosen['loading']], 'the list is open with its loading sign');
        self::assertSame(['Ravensburger', '', 'flower', ['+flower']], [$typed['brand'], $typed['brandText'], $typed['puzzleText'], $typed['rows']]);
        self::assertSame(['Ravensburger', 'flower', null], [$listed['brand'], $listed['puzzleText'], $listed['puzzle']]);
        self::assertSame(['Flower Shop', '+flower'], $listed['rows'], '"Add as new" is the last row');
        self::assertFalse($listed['loading']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWaysToChooseABrand(): iterable
    {
        yield 'a tap in the list' => ['tap'];
        yield 'Enter' => ['enter'];
    }

    public function testEnterWaitsForTheBrandsPuzzles(): void
    {
        [, , $waiting, $listed] = $this->typed([['choose' => 'Rav'], ['keys' => 'flower'], ['press' => 'Enter', 'wait' => 500], ['wait' => 3500]], ['puzzleDelayMs' => 3000]);

        self::assertSame(['flower', null, true, false], [$waiting['puzzleText'], $waiting['puzzle'], $waiting['loading'], $waiting['newPuzzleShown']]);
        self::assertSame(['Ravensburger', self::PUZZLE, false], [$listed['brand'], $listed['puzzleValue'], $listed['newPuzzleShown']], 'what Enter does with the list here');
    }

    public function testAnEnterFollowedByMoreTypingIsForgotten(): void
    {
        $steps = $this->typed([['choose' => 'Rav'], ['keys' => 'flower'], ['press' => 'Enter'], ['keys' => ' s'], ['wait' => 3500]], ['puzzleDelayMs' => 3000]);

        self::assertSame(['flower s', '', true], [$steps[4]['puzzleText'], $steps[4]['puzzleValue'], $steps[4]['puzzleOpen']]);
    }

    /**
     * A name typed and left before the list: chosen only when exactly one puzzle of the brand has exactly it
     *
     * @param list<array<string, mixed>> $puzzles
     * @param array<string, mixed> $filled
     */
    #[DataProvider('provideNamesLeftBeforeTheList')]
    public function testANameLeftBeforeTheList(string $name, array $puzzles, array $filled, string $expected): void
    {
        [, , $left, , $listed] = $this->typed([['choose' => 'Rav'], ['keys' => $name], ['tap' => 'time', 'wait' => 500], $filled, ['wait' => 3500]], ['puzzleAnswers' => [['delayMs' => 3000, 'results' => $puzzles]]]);

        self::assertSame(['time', 'Ravensburger', trim($name)], [$left['cursor'], $left['brand'], $left['puzzleValue']]);
        self::assertSame(['time', false, 'Ravensburger', $expected], [$listed['cursor'], $listed['puzzleOpen'], $listed['brand'], $listed['puzzleValue']], 'the player is never pulled back');
        self::assertSame($expected !== self::PUZZLE, $listed['newPuzzleShown']);
    }

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>, array<string, mixed>, string}>
     */
    public static function provideNamesLeftBeforeTheList(): iterable
    {
        $shop = self::puzzle(self::PUZZLE, 'Flower Shop', 500);
        $nothing = ['wait' => 20];

        yield 'exactly one, capitals and spaces aside' => [' flower shop', [$shop, self::puzzle(self::OTHER_PUZZLE, 'Flower Shop at Night', 500)], $nothing, self::PUZZLE];
        yield 'two of that name' => ['Flower Shop', [$shop, self::puzzle(self::OTHER_PUZZLE, 'Flower Shop', 1000)], $nothing, 'Flower Shop'];
        yield 'only the beginning of a name' => ['Flower', [$shop], $nothing, 'Flower'];
        yield 'the same pieces' => ['Flower Shop', [$shop], ['pieces' => '500'], self::PUZZLE];
        yield 'other pieces' => ['Flower Shop', [$shop], ['pieces' => '1000'], 'Flower Shop'];
        yield 'more of the new puzzle filled in' => ['Flower Shop', [$shop], ['brandCode' => '12345'], 'Flower Shop'];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('provideFailedPuzzles')]
    public function testAFailedListWipesNothing(array $answer): void
    {
        [, , $waiting, $failed, $again] = $this->typed([['choose' => 'Rav'], ['keys' => 'flower shop'], ['press' => 'Enter', 'wait' => 400], ['wait' => 11000], ['press' => 'Enter', 'wait' => 400]], $answer);

        self::assertTrue($waiting['loading']);
        self::assertSame(['puzzle', 'Ravensburger', 'flower shop', ''], [$failed['cursor'], $failed['brand'], $failed['puzzleText'], $failed['puzzleValue']]);
        self::assertSame([false, false, ['+flower shop']], [$failed['loading'], $failed['enterWaits'], $failed['rows']]);
        self::assertSame(['Ravensburger', 'flower shop', true], [$again['brand'], $again['puzzleValue'], $again['newPuzzleShown']], 'Enter works as with any new puzzle');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideFailedPuzzles(): iterable
    {
        yield 'an error' => [['puzzleAnswer' => 500, 'puzzleDelayMs' => 3000]];
        yield 'no connection' => [['puzzleAnswer' => 'network', 'puzzleDelayMs' => 3000]];
    }

    public function testAFailedListSaysSoAndIsAskedForAgainFromTheList(): void
    {
        $steps = $this->typed([['choose' => 'Rav'], ['keys' => 'flower', 'wait' => 400], ['wait' => 1500], ['again' => 'list', 'wait' => 400], ['wait' => 1500]], ['puzzleAnswers' => [['status' => 500, 'delayMs' => 1000], ['results' => [self::puzzle(self::PUZZLE, 'Flower Shop', 500)], 'delayMs' => 1000]]]);

        self::assertSame([null, 0], [$steps[1]['failed'], $steps[1]['failedLines']], 'still loading');
        self::assertSame(['Not loaded.Again', ['+flower'], 2], [$steps[2]['failedInList'], $steps[2]['rows'], $steps[2]['failedLines']]);
        self::assertSame(['puzzle', 'flower', true, 'Loading', ['+flower']], [$steps[3]['cursor'], $steps[3]['puzzleText'], $steps[3]['loading'], $steps[3]['failedInList'], $steps[3]['rows']]);
        self::assertSame([[84, 84], [84, 84]], [$steps[2]['failedHeights'], $steps[3]['failedHeights']], '"Add as new" does not move up under the finger');
        self::assertSame(['puzzle', 'flower', ['Flower Shop', '+flower'], 0, 2], [$steps[4]['cursor'], $steps[4]['puzzleText'], $steps[4]['rows'], $steps[4]['failedLines'], $steps[4]['puzzleFetches']]);
    }

    /**
     * The name typed and left stands as a new puzzle; the list that comes after all shows that it exists
     */
    #[DataProvider('provideAgainUnderTheField')]
    public function testAFailedListIsAskedForAgainFromUnderTheField(bool $touch, string $cursor): void
    {
        $steps = $this->typed([['viewport' => 700], ['choose' => 'Rav'], ['keys' => 'flower shop'], ['tap' => 'time', 'wait' => 1500], ['again' => 'field', 'wait' => 400], ['wait' => 1500]], ['touch' => $touch, 'puzzleAnswers' => [['status' => 500, 'delayMs' => 1000], ['results' => [self::puzzle(self::PUZZLE, 'Flower Shop', 500)], 'delayMs' => 1000]]]);

        self::assertSame(['time', 'flower shop', 'Not loaded.Again'], [$steps[3]['cursor'], $steps[3]['puzzleValue'], $steps[3]['failed']]);
        self::assertSame([$cursor, 'Loading', [84, $touch ? 0 : 84], 2], [$steps[4]['cursor'], $steps[4]['failed'], $steps[4]['failedHeights'], $steps[4]['puzzleFetches']]);
        // A chosen puzzle takes the cursor out of the picker, as after any choice
        self::assertSame([$touch ? 'time' : 'BODY', self::PUZZLE, 0, 2], [$steps[5]['cursor'], $steps[5]['puzzleValue'], $steps[5]['failedLines'], $steps[5]['puzzleFetches']]);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideAgainUnderTheField(): iterable
    {
        yield 'a phone: no keyboard opens for it' => [true, 'time'];
        yield 'a computer: on to Puzzle' => [false, 'puzzle'];
    }

    /**
     * Nothing typed goes without a word
     *
     * @param list<array<string, mixed>> $puzzles
     * @param array<string, mixed> $filled
     */
    #[DataProvider('provideNotChosenAfterAgain')]
    public function testTryAgainNeverGuesses(array $puzzles, array $filled): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 400], ['keys' => 'flower shop'], ['tap' => 'time'], $filled, ['again' => 'field', 'wait' => 1500]], ['touch' => true, 'puzzleAnswers' => [['status' => 500], ['results' => $puzzles]]]);

        self::assertSame(['flower shop', true, 0], [$steps[4]['puzzleValue'], $steps[4]['newPuzzleShown'], $steps[4]['failedLines']]);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, array<string, mixed>}>
     */
    public static function provideNotChosenAfterAgain(): iterable
    {
        $shop = self::puzzle(self::PUZZLE, 'Flower Shop', 500);

        yield 'two of that name' => [[$shop, self::puzzle(self::OTHER_PUZZLE, 'Flower Shop', 1000)], ['wait' => 20]];
        yield 'other pieces' => [[$shop], ['pieces' => '1000']];
        yield 'a brand code typed' => [[$shop], ['brandCode' => '12345']];
        yield 'a barcode typed' => [[$shop], ['typedEan' => '4005556147090']];
    }

    public function testComingBackToPuzzleAsksForAFailedListAgain(): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 1500], ['tap' => 'time'], ['into' => 'puzzle', 'wait' => 400], ['wait' => 1500], ['tap' => 'time'], ['into' => 'puzzle', 'wait' => 400], ['wait' => 1500]], ['puzzleAnswers' => [['status' => 500], ['status' => 500, 'delayMs' => 1000], ['results' => [self::puzzle(self::PUZZLE, 'Flower Shop', 500)], 'delayMs' => 1000]]]);

        self::assertSame(['Not loaded.Again', 1], [$steps[0]['failed'], $steps[0]['puzzleFetches']]);
        self::assertSame([true, 2], [$steps[2]['loading'], $steps[2]['puzzleFetches']]);
        self::assertSame(['Not loaded.Again', 2], [$steps[3]['failed'], $steps[3]['puzzleFetches']], 'failed again: never by itself');
        self::assertSame([['Flower Shop'], 0, 3], [$steps[6]['rows'], $steps[6]['failedLines'], $steps[6]['puzzleFetches']]);
    }

    /**
     * Tab from Puzzle goes to the button under it, and leaving creates the typed puzzle: the button must still be there
     */
    public function testLeavingWithATypedNameKeepsTheVeryButton(): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 400], ['keys' => 'flower shop', 'wait' => 400], ['toAgain' => true, 'wait' => 400]], ['puzzleAnswers' => [['status' => 500]]]);

        self::assertSame(['BUTTON', 'flower shop', 2], [$steps[2]['cursor'], $steps[2]['puzzleValue'], $steps[2]['failedLines']]);
    }

    public function testAnotherBrandTakesTheFailedLineAway(): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 400], ['choose' => 'Tre', 'wait' => 100], ['wait' => 1500]], ['puzzleAnswers' => [['status' => 500], ['results' => [self::puzzle(self::PUZZLE, 'Flower Shop', 500)], 'delayMs' => 1000]]]);

        self::assertSame(['Not loaded.Again', 0, 0], [$steps[0]['failed'], $steps[1]['failedLines'], $steps[2]['failedLines']]);
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('provideNoFailedLine')]
    public function testNoFailedLine(array $scenario): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 1500], ['tap' => 'time'], ['into' => 'puzzle', 'wait' => 400]], $scenario);

        self::assertSame([1, 0], [$steps[0]['puzzleFetches'], $steps[0]['failedLines']]);
        self::assertSame([1, 0, false], [$steps[2]['puzzleFetches'], $steps[2]['failedLines'], $steps[2]['loading']], 'nothing is asked for again');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideNoFailedLine(): iterable
    {
        yield 'a brand without puzzles' => [['puzzleAnswers' => [['results' => []]]]];
        yield 'a brand that is gone' => [['puzzleAnswers' => [['status' => 404]]]];
        yield 'a form without the words (organisers)' => [['puzzleAnswers' => [['status' => 500]], 'page' => ['noFailedWords' => true]]];
    }

    /**
     * After ten seconds Enter does nothing, whether pressed before or after: it neither adds, nor chooses, nor sends the
     * form. The loading sign turns as long as that is so. Once the list is here Enter works again
     */
    public function testAfterTenSecondsEnterDoesNothingUntilTheListIsHere(): void
    {
        $steps = $this->typed([['choose' => 'Rav'], ['keys' => 'flower'], ['press' => 'Enter', 'wait' => 11000], ['press' => 'Enter', 'wait' => 400], ['wait' => 5000], ['press' => 'Enter', 'wait' => 400]], ['puzzleDelayMs' => 15000]);

        foreach ([$steps[2], $steps[3]] as $late) {
            self::assertSame(['puzzle', 'Ravensburger', 'flower', '', false], [$late['cursor'], $late['brand'], $late['puzzleText'], $late['puzzleValue'], $late['newPuzzleShown']]);
            self::assertSame([true, true, ['+flower'], 0], [$late['loading'], $late['enterWaits'], $late['rows'], $late['enterLeftToTheForm']]);
        }

        self::assertSame(['flower', '', ['Flower Shop', '+flower']], [$steps[4]['puzzleText'], $steps[4]['puzzleValue'], $steps[4]['rows']], 'the old Enter is forgotten');
        self::assertSame([false, false], [$steps[4]['loading'], $steps[4]['enterWaits']]);
        self::assertSame(self::PUZZLE, $steps[5]['puzzleValue']);
    }

    /**
     * A request that never ends: Enter stays without effect, the name is added by leaving the field or by the row
     */
    public function testWithoutAnyAnswerTheNameIsStillAddedByLeavingTheField(): void
    {
        $steps = $this->typed([['choose' => 'Rav'], ['keys' => 'flower', 'wait' => 11000], ['press' => 'Enter', 'wait' => 400], ['tap' => 'time', 'wait' => 400]], ['puzzleAnswers' => [['hang' => true]]]);

        self::assertSame(['flower', ''], [$steps[2]['puzzleText'], $steps[2]['puzzleValue']]);
        self::assertSame(['time', 'Ravensburger', 'flower', true], [$steps[3]['cursor'], $steps[3]['brand'], $steps[3]['puzzleValue'], $steps[3]['newPuzzleShown']]);
    }

    /**
     * A scan that found several brands opens Brand's list itself. On a phone no keyboard is open then and none may open: the
     * cursor goes away; with a mouse it goes on to Puzzle as after any other brand
     */
    #[DataProvider('provideDevices')]
    public function testOneOfSeveralScannedBrands(bool $touch, string $cursor, bool $open): void
    {
        $steps = $this->typed([['scanBrands' => [['id' => self::RAVENSBURGER, 'name' => 'Ravensburger'], ['id' => '018d0001-0000-0000-0000-000000000008', 'name' => 'Scanned Two']], 'wait' => 400], ['tapRow' => true, 'wait' => 400], ['wait' => 3500]], ['touch' => $touch, 'puzzleDelayMs' => 3000]);

        self::assertSame(['brand', true], [$steps[0]['cursor'], $steps[0]['brandOpen']]);
        self::assertSame([$cursor, 'Ravensburger'], [$steps[1]['cursor'], $steps[1]['brand']]);
        self::assertSame([$cursor, $open], [$steps[2]['cursor'], $steps[2]['puzzleOpen']]);
    }

    /**
     * @return iterable<string, array{bool, string, bool}>
     */
    public static function provideDevices(): iterable
    {
        yield 'a phone' => [true, 'BODY', false];
        yield 'a computer' => [false, 'puzzle', true];
    }

    /**
     * Android's Back closes the keyboard, the cursor stays in Brand. A brand tapped then: the cursor goes away, or Android opens
     * the keyboard again after the tap
     *
     * @param list<int> $heights what is seen of the page (700 without a keyboard), the first $before of them before the cursor is in Brand
     */
    #[DataProvider('provideKeyboards')]
    public function testABrandTappedAfterTheKeyboardWasClosed(bool $touch, array $heights, string $cursor, int $before = 0): void
    {
        $seenHeights = array_map(static fn (int $height): array => ['viewport' => $height], $heights);
        $steps = [...array_splice($seenHeights, 0, $before), ['into' => 'brand', 'keys' => 'rav', 'wait' => 400], ...$seenHeights, ['tapRow' => true, 'wait' => 400]];
        $seen = $this->typed($steps, ['touch' => $touch]);
        $tapped = $seen[count($steps) - 1];

        self::assertSame([$cursor, 'Ravensburger', $cursor === 'puzzle'], [$tapped['cursor'], $tapped['brand'], $tapped['puzzleOpen']]);
    }

    /**
     * @return iterable<string, array{0: bool, 1: list<int>, 2: string, 3?: int}>
     */
    public static function provideKeyboards(): iterable
    {
        yield 'open' => [true, [460], 'puzzle'];
        yield 'open, the app\'s page lower for a moment' => [true, [375, 463], 'puzzle'];
        yield 'open since another field' => [true, [507, 375, 463], 'puzzle', 1];
        yield 'closed' => [true, [460, 700], 'BODY'];
        yield 'open since another field, then closed' => [true, [507, 463, 700], 'BODY', 1];
        yield 'closed in another field, open in Brand' => [true, [507, 700, 463], 'puzzle', 2];
        yield 'closed and opened again' => [true, [460, 700, 460], 'puzzle'];
        yield 'only the browser\'s bar went away' => [true, [460, 516], 'puzzle'];
        yield 'none on the screen: a tablet with a keyboard' => [true, [], 'puzzle'];
        yield 'a window made higher with a mouse' => [false, [460, 700], 'puzzle'];
    }

    public function testEnterInTheEmptyPuzzleSendsNothingWhileTheListIsOnItsWay(): void
    {
        $steps = $this->typed([['choose' => 'Rav'], ['press' => 'Escape'], ['press' => 'Enter']], ['puzzleDelayMs' => 3000]);

        self::assertSame(['puzzle', '', 0], [$steps[2]['cursor'], $steps[2]['puzzleValue'], $steps[2]['enterLeftToTheForm']]);
    }

    /**
     * The first brand's puzzles come after the second brand's
     */
    public function testABrandChangedTwiceQuicklyKeepsItsOwnPuzzles(): void
    {
        [, $second, $listed, $late] = $this->typed([['choose' => 'Rav'], ['choose' => 'Tre'], ['wait' => 1200], ['wait' => 4000]], ['puzzleAnswers' => [
            ['delayMs' => 4000, 'results' => [self::puzzle(self::PUZZLE, 'Flower Shop', 500)]],
            ['delayMs' => 1000, 'results' => [self::puzzle(self::OTHER_PUZZLE, 'Old Harbour', 1000)]],
        ]]);

        self::assertSame(['Trefl', 'puzzle', true, []], [$second['brand'], $second['cursor'], $second['loading'], $second['rows']]);
        self::assertSame(['Trefl', ['Old Harbour']], [$listed['brand'], $listed['rows']]);
        self::assertSame(['Trefl', ['Old Harbour'], false], [$late['brand'], $late['rows'], $late['loading']], 'the late answer is ignored');
    }

    public function testTheOldBrandsPuzzlesAreGoneWhileTheNewOnesCome(): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 300], ['choose' => 'Tre'], ['keys' => 'flower', 'wait' => 400]], ['puzzleAnswers' => [
            ['results' => [self::puzzle(self::PUZZLE, 'Flower Shop', 500)]],
            ['delayMs' => 3000, 'results' => []],
        ]]);

        self::assertSame(['Flower Shop'], $steps[0]['rows']);
        self::assertSame(['+flower'], $steps[2]['rows']);
    }

    /**
     * A brand typed and left with a tap elsewhere is chosen, the player stays where they went
     */
    public function testABrandLeftForAnotherFieldPullsNobodyBack(): void
    {
        [, $left, $listed] = $this->typed([['into' => 'brand', 'keys' => 'ravensburger'], ['tap' => 'time', 'wait' => 400], ['wait' => 3500]], ['puzzleDelayMs' => 3000]);

        self::assertSame(['time', 'Ravensburger', false], [$left['cursor'], $left['brand'], $left['puzzleOpen']]);
        self::assertSame(['time', 'Ravensburger', false], [$listed['cursor'], $listed['brand'], $listed['puzzleOpen']]);
    }

    public function testTabAfterATypedBrandGoesToPuzzle(): void
    {
        [, $chosen] = $this->typed([['into' => 'brand', 'keys' => 'ravensburger'], ['press' => 'Tab', 'wait' => 400]], []);

        self::assertSame(['puzzle', 'Ravensburger', ['Flower Shop']], [$chosen['cursor'], $chosen['brand'], $chosen['rows']]);
    }

    /**
     * A new brand has no list to wait for: the keys after it are the new puzzle's name
     */
    public function testTheNextKeysAfterANewBrandGoToPuzzle(): void
    {
        [, $created, $typed, $entered] = $this->typed([['into' => 'brand', 'keys' => 'Small Studio'], ['press' => 'Enter'], ['keys' => 'flower', 'wait' => 400], ['press' => 'Enter']], []);

        self::assertSame(['puzzle', 'Small Studio', false, false], [$created['cursor'], $created['brand'], $created['puzzleOpen'], $created['loading']]);
        self::assertSame(['Small Studio', 'flower'], [$typed['brand'], $typed['puzzleText']]);
        self::assertSame(['Small Studio', 'flower', true], [$entered['brand'], $entered['puzzleValue'], $entered['newPuzzleShown']]);
    }

    public function testLeavingRightAfterAKeyPullsNobodyBack(): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 400], ['keys' => 'flower'], ['tap' => 'time', 'wait' => 600]], []);

        self::assertSame(['time', false, 'flower'], [$steps[2]['cursor'], $steps[2]['puzzleOpen'], $steps[2]['puzzleValue']]);
    }

    /**
     * A refused save's typed puzzle stays typed, also when the brand has one of that name: the player saw it as new
     */
    public function testARefusedSavesTypedPuzzleStaysTyped(): void
    {
        [$before, $listed] = $this->typed([['wait' => 20], ['wait' => 3500]], ['puzzleDelayMs' => 3000, 'page' => [
            'brand' => self::RAVENSBURGER,
            'embeddedBrands' => [['value' => self::RAVENSBURGER, 'text' => '<div class="brand">Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => '']],
            'puzzle' => 'Flower Shop',
        ]]);

        self::assertFalse($before['loading']);
        self::assertSame(['Flower Shop', true, false], [$listed['puzzleValue'], $listed['newPuzzleShown'], $listed['puzzleOpen']]);
    }

    /**
     * The edit form takes no new brand or puzzle, no form a new event: a search without a hit says so
     */
    public function testASearchWithoutAHitSaysSoOnTheEditForm(): void
    {
        $steps = $this->typed([
            ['into' => 'puzzle', 'keys' => 'zz', 'wait' => 400], ['press' => 'Enter'],
            ['paste' => 'flow', 'in' => 'puzzle', 'wait' => 400], ['paste' => '', 'in' => 'puzzle', 'wait' => 400],
            ['into' => 'brand', 'keys' => 'qq', 'wait' => 400],
            ['paste' => ' <b>$& ', 'in' => 'brand', 'wait' => 400],
            ['into' => 'competition', 'keys' => 'zz', 'wait' => 800],
        ], ['page' => $this->editForm(), 'editionAnswers' => [['options' => []]]]);

        self::assertSame([['puzzle: Nothing for “zz”'], [], true], [$steps[0]['nothingFound'], $steps[0]['rows'], $steps[0]['puzzleOpen']]);
        self::assertSame([['puzzle: Nothing for “zz”'], 0, self::PUZZLE], [$steps[1]['nothingFound'], $steps[1]['enterLeftToTheForm'], $steps[1]['puzzleValue']], 'Enter in the open list sends nothing');
        self::assertSame([[], ['Flower Shop']], [$steps[2]['nothingFound'], $steps[2]['rows']]);
        self::assertSame([], $steps[3]['nothingFound'], 'nothing typed');
        self::assertSame(['brand: Nothing for “qq”'], $steps[4]['nothingFound']);
        self::assertSame(['brand: Nothing for “&lt;b&gt;$&amp;”'], $steps[5]['nothingFound'], 'as text');
        self::assertSame(['competition: Nothing for “zz”'], $steps[6]['nothingFound']);
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('providePuzzlesNotKnown')]
    public function testNothingIsSaidWithoutTheBrandsPuzzles(array $scenario): void
    {
        [$step] = $this->typed([['into' => 'puzzle', 'keys' => 'zz', 'wait' => 400]], [...$scenario, 'page' => $this->editForm()]);

        self::assertSame(['zz', []], [$step['puzzleText'], $step['nothingFound']]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function providePuzzlesNotKnown(): iterable
    {
        yield 'still on their way' => [['puzzleDelayMs' => 5000]];
        yield 'an error' => [['puzzleAnswer' => 500]];
        yield 'no connection' => [['puzzleAnswer' => 'network']];
    }

    public function testAnEventSearchSaysNothingFoundOnlyAfterTheEditionsAnswered(): void
    {
        $steps = $this->typed([['into' => 'competition', 'keys' => 'z', 'wait' => 400], ['keys' => 'z', 'wait' => 700], ['wait' => 1500]], ['editionAnswers' => [['delayMs' => 1000]]]);

        self::assertSame([], $steps[0]['nothingFound'], 'one letter asks for no editions');
        self::assertSame([[], true], [$steps[1]['nothingFound'], $steps[1]['competitionLoading']]);
        self::assertSame([['competition: Nothing for “zz”'], false], [$steps[2]['nothingFound'], $steps[2]['competitionLoading']]);
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('provideEventsNotKnown')]
    public function testAnEventSearchThatFailedSaysSoAndNeverThatNothingWasFound(array $scenario): void
    {
        [$step] = $this->typed([['into' => 'competition', 'keys' => 'zz', 'wait' => 1500]], $scenario);

        self::assertSame([[], true, 'Not loadedAgain'], [$step['nothingFound'], $step['competitionOpen'], $step['competitionFailed']]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideEventsNotKnown(): iterable
    {
        yield 'the editions: an error' => [['editionAnswers' => [['status' => 500]]]];
        yield 'the editions: no connection' => [['editionAnswers' => [['network' => true]]]];
        yield 'the list of events' => [['competitionAnswers' => [['status' => 500], ['status' => 500]], 'editionAnswers' => [['options' => []]]]];
    }

    /**
     * On the add form "Add as a new …" says it
     */
    public function testBrandAndPuzzleOfTheAddFormKeepAddAsNew(): void
    {
        $steps = $this->typed([['choose' => 'Rav', 'wait' => 400], ['keys' => 'zz', 'wait' => 400]], []);

        self::assertSame([['+zz'], []], [$steps[1]['rows'], $steps[1]['nothingFound']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function editForm(): array
    {
        $brand = static fn (string $id, string $name): array => ['value' => $id, 'text' => $name, 'name' => $name, 'eanPrefix' => ''];

        return ['noNewNames' => true, 'noListUrl' => true, 'brand' => self::RAVENSBURGER, 'puzzle' => self::PUZZLE, 'embeddedBrands' => [$brand(self::RAVENSBURGER, 'Ravensburger'), $brand('018d0001-0000-0000-0000-000000000002', 'Trefl')]];
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @param array<string, mixed> $scenario
     * @return list<array<string, mixed>>
     */
    private function typed(array $steps, array $scenario): array
    {
        $facts = $this->scenario([...$scenario, 'name' => 'keys', 'keysAfterBrand' => true, 'steps' => $steps]);

        /** @var list<array<string, mixed>> $seen */
        $seen = $facts['steps'];
        self::assertCount(count($steps), $seen);

        return $seen;
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array<mixed>
     */
    private function watchedPicker(array $scenario, bool|string $watch = true): array
    {
        return self::picker($this->scenario([...$scenario, 'name' => 'watched-picker', 'watchPicker' => $watch]));
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<mixed>
     */
    private static function picker(array $facts): array
    {
        self::assertIsArray($facts['picker']);

        return $facts['picker'];
    }

    /**
     * A big brand's list, longer than what Tom Select draws (50 rows), and a puzzle far down it
     *
     * @return array{list<array<string, mixed>>, string}
     */
    private static function longList(): array
    {
        $puzzles = [];

        for ($i = 1; $i <= 120; $i++) {
            $puzzles[] = self::puzzle(sprintf('018d0003-0000-0000-0000-%012d', $i), sprintf('Puzzle %03d', $i), 1000);
        }

        return [$puzzles, '018d0003-0000-0000-0000-000000000100'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function puzzle(string $id, string $name, int $pieces): array
    {
        return ['value' => $id, 'text' => '<div>' . $name . '</div>', 'name' => $name, 'piecesCount' => $pieces];
    }

    /**
     * @param array<mixed> $facts
     */
    private static function field(array $facts, string $key, string $field): mixed
    {
        $values = $facts[$key];
        self::assertIsArray($values);

        return $values[$field] ?? null;
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array<string, mixed>
     */
    private function scenario(array $scenario): array
    {
        $facts = ScriptHarnessProcess::run(self::HARNESS, $scenario);
        self::assertIsArray($facts);

        /** @var array<string, mixed> $facts */
        return $facts;
    }

    /**
     * @return array<string, mixed>
     */
    private static function cardPage(): array
    {
        return [
            'card' => true,
            'brand' => self::RAVENSBURGER,
            'puzzle' => self::OTHER_PUZZLE,
            'embeddedBrands' => [['value' => self::RAVENSBURGER, 'text' => '<div>Ravensburger (20)</div>', 'name' => 'Ravensburger', 'eanPrefix' => '']],
        ];
    }
}
