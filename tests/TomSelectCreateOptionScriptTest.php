<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The pickers that can add something new (assets/tom_select_create_option.js, realMatchesFirst): "Add as a new …" was the first
 * row of the list, above the real matches, so the easy tap made a duplicate puzzle or brand (Jan, 2026-12-04). The
 * real matches come first now, the first of them highlighted (Enter picks it), the card last; with no match the card is
 * the only row. Runs the real Tom Select in jsdom under node (tests/tom-select-create-option-harness.mjs).
 */
final class TomSelectCreateOptionScriptTest extends TestCase
{
    private const array BRANDS = [
        ['value' => 'b1', 'name' => 'Ravensburger'],
        ['value' => 'b2', 'name' => 'Travel Puzzles'],
        ['value' => 'b3', 'name' => 'MyRavensburger'],
        ['value' => 'b4', 'name' => 'Trefl'],
    ];

    private const array PUZZLES = [
        ['value' => 'p1', 'name' => '1000 Kisses'],
        ['value' => 'p2', 'name' => 'Flower Shop'],
        ['value' => 'p3', 'name' => 'Flower Power'],
    ];

    public function testTheRealMatchesComeFirstAndEnterPicksTheFirstOfThem(): void
    {
        $result = $this->scenario(['options' => self::BRANDS, 'typed' => 'rav', 'keys' => ['Enter']]);

        self::assertSame(['*Ravensburger', 'Travel Puzzles', 'MyRavensburger', '+rav'], $result['rows']);
        self::assertTrue($result['lastRowIsCreate']);
        self::assertSame('Ravensburger', $result['picked']);
        self::assertTrue($result['sticky'], 'the card stays in view at the bottom of the list');
    }

    public function testTheCardIsStillThereToPickAtTheEnd(): void
    {
        $result = $this->scenario(['options' => self::PUZZLES, 'typed' => 'flower shop', 'keys' => ['ArrowDown', 'Enter']]);

        self::assertSame(['*Flower Shop', '+flower shop'], $result['rows']);
        self::assertSame('flower shop', $result['value'], 'a new puzzle, created as before');
    }

    /**
     * "Flower. Shop" was no match, so Enter made a second Flower Shop. Only the pickers with the `loose` field search
     * so (puzzles, brands)
     */
    public function testAPuzzleIsFoundWithPunctuationItsNameLacks(): void
    {
        $puzzle = ['options' => self::PUZZLES, 'typed' => 'Flower. Shop', 'keys' => ['Enter'], 'searchField' => PuzzleChoicesBuilder::SEARCH_FIELDS];
        $result = $this->scenario($puzzle);

        self::assertSame(['*Flower Shop', '+Flower. Shop'], $result['rows']);
        self::assertSame('Flower Shop', $result['picked']);

        $new = $this->scenario([...$puzzle, 'keys' => ['ArrowDown', 'Enter']]);
        self::assertSame('Flower. Shop', $new['value'], 'still there to add as a new one, as typed');

        self::assertSame(['*+Flower. Shop'], $this->scenario([...$puzzle, 'searchField' => ['name']])['rows']);
    }

    public function testABrandIsFoundWithOtherPunctuationThanItsNameHas(): void
    {
        $names = ['Toys', 'D-Toys', 'Cobble Hill', 'Trefl'];
        $brand = ['searchField' => BrandChoicesBuilder::SEARCH_FIELDS, 'options' => array_map(static fn (string $name): array => ['value' => $name, 'name' => $name, 'eanPrefix' => '', 'loose' => SearchText::withoutPunctuation([$name])], $names)];
        $rows = array_column($this->answers(array_map(static fn (string $typed): array => [...$brand, 'typed' => $typed], ['cobble-hill', 'D.Toys', 'dtoys', 'toys'])), 'rows');

        self::assertSame([
            ['*Cobble Hill', '+cobble-hill'],
            ['*D-Toys', '+D.Toys'],
            ['*D-Toys', '+dtoys'],
            ['*Toys', 'D-Toys', '+toys'],
        ], $rows);
    }

    /**
     * Adding several puzzles at once has a picker of its own, its list from another address
     */
    public function testAddingSeveralAtOnceTakesTheSameBrand(): void
    {
        $brands = array_map(static fn (string $name): array => ['value' => 'id of ' . $name, 'text' => $name, 'count' => 1, 'logo' => null, 'eanPrefix' => '', 'loose' => SearchText::withoutPunctuation([$name])], ['Trefl', 'D-Toys', 'Čech']);
        $picker = ['groups' => [], 'brands' => true, 'found' => $brands, 'searchTakes' => 10];
        [$enter, $left, $accent] = $this->answers([[...$picker, 'typed' => 'dtoys', 'keys' => ['Enter']], [...$picker, 'typed' => 'D.Toys', 'leave' => true], [...$picker, 'typed' => 'Cech', 'leave' => true]]);

        self::assertSame(['*D-Toys', '+dtoys'], $enter['rows']);
        self::assertSame(['id of D-Toys', 'id of D-Toys'], [$enter['value'], $left['value']]);
        self::assertSame('Cech', $accent['value'], 'only the punctuation: another accent is another name here');
    }

    public function testWithoutAMatchTheCardIsTheOnlyRowAndEnterCreates(): void
    {
        $result = $this->scenario(['options' => self::BRANDS, 'typed' => 'Zzyzx Puzzles', 'keys' => ['Enter']]);

        self::assertSame(['*+Zzyzx Puzzles'], $result['rows']);
        self::assertSame('Zzyzx Puzzles', $result['value']);
    }

    /**
     * The add form's explanation under the rows (assets/tom_select_list_help.js): once, never a row to pick, the same
     * picking as without it, and a screen reader hears the help on the field itself
     */
    public function testTheExplanationStandsUnderTheRowsAndChangesNothing(): void
    {
        $help = 'Not in the list? Type the name <b>& add it</b>.';
        [$with, $without] = $this->answers([
            ['options' => self::BRANDS, 'typed' => 'rav', 'keys' => ['ArrowDown', 'Enter'], 'help' => $help],
            ['options' => self::BRANDS, 'typed' => 'rav', 'keys' => ['ArrowDown', 'Enter']],
        ]);

        self::assertSame([[$help], 'field_help'], [$with['help'], $with['describedBy']]);
        self::assertSame([[], null], [$without['help'], $without['describedBy']]);
        unset($with['help'], $with['describedBy'], $without['help'], $without['describedBy']);
        self::assertSame($without, $with);
    }

    /**
     * With Tom Select's 300 ms between a keystroke and the list, a quick "flower⏎" met the list of what was there
     * before the typing: the browser picked "1000 Kisses". Enter now builds the list of the typed text first
     */
    public function testEnterRightAfterTypingPicksTheMatchOfWhatWasTyped(): void
    {
        $result = $this->scenario(['options' => self::PUZZLES, 'typed' => 'flower', 'wait' => false, 'keys' => ['Enter']]);

        self::assertSame([], $result['rows'], 'Enter came before Tom Select built the list');
        self::assertSame('Flower Shop', $result['picked']);
    }

    /**
     * The puzzle picker gets its brand's puzzles after a fetch and builds the open list again - the card stays last
     */
    public function testOptionsArrivingLaterKeepTheCardLast(): void
    {
        $result = $this->scenario(['options' => [], 'typed' => 'flower', 'later' => self::PUZZLES]);

        self::assertSame(['*Flower Shop', 'Flower Power', '+flower'], $result['rows']);
        self::assertTrue($result['lastRowIsCreate']);
    }

    /**
     * "Who borrows it?" and the multiscan tray: the suggestions keep their groups, a typed name goes below the real players
     * of that name - also when the search answers after the list was built - and Enter takes the first real one.
     */
    public function testATypedNameStandsBelowTheRealPlayersOfThatName(): void
    {
        $person = [
            'groups' => [
                'Lent to before' => [['value' => 'Wanda Withoutaccount', 'text' => 'Wanda Withoutaccount']],
                'Favourites' => [['value' => '#PIPER1', 'text' => 'Piper Wandering', 'code' => 'PIPER1']],
            ],
            'found' => [['code' => 'WANDA9', 'label' => 'Wanda Playerson', 'avatar' => null]],
            'searchTakes' => 200,
            'keys' => ['Enter'],
        ];

        $wanda = $this->answers([[...$person, 'typed' => 'wand']])[0];
        self::assertSame(['*Wanda Withoutaccount', 'Piper Wandering'], $wanda['beforeTyping']);
        self::assertSame(['*Wanda Withoutaccount', 'Piper Wandering', '+wand'], $wanda['whileSearching']);
        self::assertSame(['*Wanda Withoutaccount', 'Piper Wandering', 'Wanda Playerson', '+wand'], $wanda['rows']);

        // Known only to the search: found, it is the highlighted one
        $playerson = $this->answers([[...$person, 'typed' => 'playerson']])[0];
        self::assertSame(['*+playerson'], $playerson['whileSearching']);
        self::assertSame(['*Wanda Playerson', '+playerson'], $playerson['rows']);
        self::assertSame('#WANDA9', $playerson['value']);
    }

    /**
     * Another action on the multiscan tray's bar may move the field in the page, and Tom Select is built anew: the person
     * found by the search or typed as a name was gone from it (2026-12-25)
     */
    public function testAPickedPersonStaysWhenTheFieldIsMovedInThePage(): void
    {
        $person = ['groups' => ['Favourites' => [['value' => '#PIPER1', 'text' => 'Piper Wandering', 'code' => 'PIPER1']]], 'searchTakes' => 50, 'keys' => ['Enter']];

        [$found, $name, $favourite] = $this->answers([
            [...$person, 'typed' => 'playerson', 'found' => [['code' => 'WANDA9', 'label' => 'Wanda Playerson', 'avatar' => null]]],
            [...$person, 'typed' => 'Nobody Known', 'found' => []],
            [...$person, 'typed' => 'piper', 'found' => []],
        ]);

        self::assertSame(['rebuilt' => true, 'value' => '#WANDA9', 'shown' => 'Wanda Playerson'], $found['afterMove']);
        self::assertSame(['rebuilt' => true, 'value' => 'Nobody Known', 'shown' => 'Nobody Known'], $name['afterMove']);
        self::assertSame(['rebuilt' => true, 'value' => '#PIPER1', 'shown' => 'Piper Wandering'], $favourite['afterMove']);
    }

    public function testAPickerWithoutCreateIsLeftAlone(): void
    {
        $result = $this->scenario(['options' => self::BRANDS, 'create' => false, 'typed' => 'rav', 'keys' => ['Enter']]);

        self::assertSame(['*Ravensburger', 'Travel Puzzles', 'MyRavensburger'], $result['rows']);
        self::assertSame('Ravensburger', $result['picked']);
    }

    /**
     * "Move to…", "Copy to…", "Add to a collection": a field that names its row by `data-create-label` has it last without a
     * word from its own script. "Mini shelf" lay under "Add as a new collection: Mini", hidden by the keyboard (2026-12-29)
     */
    public function testAFieldWithItsOwnWordsForTheRowHasItLastToo(): void
    {
        $collections = ['options' => [['value' => 'c1', 'name' => 'Mini shelf'], ['value' => 'c2', 'name' => 'Attic']], 'firstMatchFirst' => false, 'label' => 'Add as a new collection', 'typed' => 'Mini'];
        [$enter, $new] = $this->answers([[...$collections, 'keys' => ['Enter']], [...$collections, 'keys' => ['ArrowDown', 'Enter']]]);

        self::assertSame(['*Mini shelf', '+Mini'], $enter['rows']);
        self::assertSame(['Add as a new collection', 'c1', true], [$enter['label'], $enter['value'], $enter['sticky']]);
        self::assertSame('Mini', $new['value']);
    }

    public function testTheCollectionsOfTheScannersTrayStandAboveTheNewOne(): void
    {
        $tray = $this->answers([['groups' => ['Collections' => [['value' => 'c1', 'text' => 'Mini shelf']]], 'collections' => true, 'found' => [], 'searchTakes' => 10, 'typed' => 'Mini', 'keys' => ['Enter']]])[0];

        self::assertSame(['*Mini shelf', '+Mini'], $tray['rows']);
        self::assertSame('c1', $tray['value']);
    }

    /**
     * Why the helper exists: Tom Select on its own puts the card above the matches
     */
    public function testTomSelectOnItsOwnListsTheCardFirst(): void
    {
        $result = $this->scenario(['options' => self::BRANDS, 'typed' => 'rav', 'firstMatchFirst' => false]);

        self::assertSame(['+rav', '*Ravensburger', 'Travel Puzzles', 'MyRavensburger'], $result['rows']);
        self::assertFalse($result['sticky']);
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array{rows: list<string>, lastRowIsCreate: bool, sticky: bool, value: string, picked: null|string}
     */
    private function scenario(array $scenario): array
    {
        /** @var array{rows: list<string>, lastRowIsCreate: bool, sticky: bool, value: string, picked: null|string} $result */
        $result = $this->answers([$scenario])[0];

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     * @return list<array<string, mixed>>
     */
    private function answers(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/tom-select-create-option-harness.mjs']);
        $process->setInput(json_encode(['scenarios' => $scenarios], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<array<string, mixed>> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($scenarios), $results);

        return $results;
    }
}
