<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Value\PickRow;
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
        $picker = self::scannerBrands(['Trefl', 'D-Toys', 'Čech']);
        [$enter, $left, $accent] = $this->answers([[...$picker, 'typed' => 'dtoys', 'keys' => ['Enter']], [...$picker, 'typed' => 'D.Toys', 'leave' => true], [...$picker, 'typed' => 'Cech', 'leave' => true]]);

        self::assertSame(['*D-Toys'], $enter['rows'], 'it is there: nothing to add');
        self::assertSame(['id of D-Toys', 'id of D-Toys'], [$enter['value'], $left['value']]);
        self::assertSame('id of Čech', $accent['value']);
    }

    /**
     * As in the add form: the best match first, and with nothing typed the most common. The brand of the barcode stands in the field before
     * the list is there; it is not the first of the list for that
     */
    public function testAddingSeveralAtOnceHasTheBrandsInTheOrderOfTheAddForm(): void
    {
        $picker = [...self::scannerBrands(['Trefl', 'Moon Harbour', 'Ravensburger']), 'chosen' => ['value' => 'id of Moon Harbour', 'text' => 'Moon Harbour']];
        [$typed, $untyped] = $this->answers([[...$picker, 'typed' => 'r'], [...$picker, 'typed' => '']]);

        self::assertSame(['Ravensburger', 'Trefl', '*Moon Harbour', '+r'], $typed['rows']);
        self::assertSame(['Trefl', '*Moon Harbour', 'Ravensburger'], $untyped['rows']);
    }

    /**
     * The row of the add form (Value\PickRow, BrandChoicesBuilder); in the field a name that was just typed keeps its plus
     */
    public function testAddingSeveralAtOnceShowsABrandLikeTheAddForm(): void
    {
        $brands = [
            ['value' => 'a', 'text' => 'Moon & <b>Sons', 'count' => 28, 'logo' => '/moon.png?a=1&b=2', 'eanPrefix' => '', 'loose' => 'moonbsons'],
            ['value' => 'b', 'text' => 'Mole Hill and Friends', 'count' => 1, 'logo' => null, 'eanPrefix' => '', 'loose' => 'molehillandfriends'],
        ];
        $picker = [...self::scannerBrands([]), 'found' => $brands];
        [$opened, $new] = $this->answers([[...$picker, 'typed' => 'puzzles', 'keys' => ['Enter']], [...$picker, 'typed' => 'mo', 'keys' => ['Enter']]]);
        $count = static fn (string $words): string => '<span class="no-highlight">' . $words . '</span>';

        self::assertSame(['*+puzzles'], $opened['rows'], 'the word beside the number is not searched');
        $markup = $new['markup'];
        self::assertIsArray($markup);
        self::assertContainsOnlyString($markup);
        self::assertSame([
            self::row(PickRow::picture('/moon.png?a=1&amp;b=2', lazy: true), 'Moon &amp; &lt;b&gt;Sons', [[$count('28 puzzles')]]),
            self::row(PickRow::sign('brand'), 'Mole Hill and Friends', [[$count('1 puzzle')]]),
        ], str_replace(['<span class="highlight">', 'Mo</span>', '></use>'], ['', 'Mo', '/>'], $markup));
        self::assertSame(self::row(PickRow::picture('/moon.png?a=1&amp;b=2', lazy: true), 'Moon &amp; &lt;b&gt;Sons', []), $new['field']);
        self::assertSame(self::row('', 'puzzles', []), $opened['field'], 'the plus is a drawing of the page, there is none here');
    }

    /**
     * No second brand is offered beside the one that is there, and leaving the field takes that one: with nothing offered, what was
     * typed must not be lost
     */
    public function testABrandThatIsThereIsNotOfferedAsNew(): void
    {
        $many = array_map(static fn (int $number): string => 'Moonharbour ' . $number, range(1, 70));
        [$capitals, $space, $like, $two, $exact, $new] = $this->answers([
            [...self::scannerBrands(['Trefl Deluxe', 'Trefl']), 'typed' => 'TREFL', 'leave' => true],
            [...self::scannerBrands([...$many, 'Moon Harbour']), 'typed' => 'moonharbour', 'leave' => true],
            [...self::scannerBrands(['Trefl']), 'typed' => 'Tref', 'leave' => true],
            [...self::scannerBrands(['Trefl', 'D-Toys', 'Toys d', 'DToys']), 'typed' => 'd. toys', 'leave' => true],
            [...self::scannerBrands(['Cech', 'Čech']), 'typed' => 'čech', 'leave' => true],
            [...self::scannerBrands(['Trefl', '???']), 'typed' => '!!!', 'leave' => true],
        ]);

        self::assertSame(['*Trefl', 'Trefl Deluxe'], $capitals['rows'], 'before the one with more puzzles');
        self::assertSame('id of Trefl', $capitals['value']);
        self::assertIsArray($space['rows']);
        self::assertSame('*Moon Harbour', $space['rows'][0], 'the search does not find it at all, and the list is cut at 60');
        self::assertNotContains('+moonharbour', $space['rows']);
        self::assertSame('id of Moon Harbour', $space['value']);
        self::assertSame([['*Trefl', '+Tref'], 'Tref'], [$like['rows'], $like['value']], 'only like it');
        self::assertIsArray($two['rows']);
        self::assertSame(['*D-Toys', 'DToys'], array_slice($two['rows'], 0, 2));
        self::assertContains('+d. toys', $two['rows'], 'nobody can know which of the two is meant');
        self::assertSame('d. toys', $two['value']);
        self::assertIsArray($exact['rows']);
        self::assertSame(['*Čech', 'id of Čech'], [$exact['rows'][0], $exact['value']], 'spelled exactly so before the other');
        self::assertSame([['*+!!!'], '!!!'], [$new['rows'], $new['value']]);
    }

    /**
     * Only signs and spaces are left out of a name, never the letters of another script: two Japanese brands are not both "nothing".
     * A name of signs alone is only itself
     */
    public function testNamesInOtherScriptsStayDifferent(): void
    {
        $names = ['月の港', 'ハト工房', 'Лунная гавань', '???'];
        $answers = $this->answers(array_map(static fn (string $typed): array => [...self::scannerBrands($names), 'typed' => $typed, 'leave' => true], ['星の港', 'バト工房', 'Лесная гавань', '月の 港', 'лунная-гавань', '???', '!!!']));

        self::assertSame(['星の港', 'バト工房', 'Лесная гавань', 'id of 月の港', 'id of Лунная гавань', 'id of ???', '!!!'], array_column($answers, 'value'));
        self::assertSame([['*+星の港'], ['*+バト工房'], ['*+Лесная гавань'], ['*月の港'], ['*Лунная гавань'], ['*???'], ['*+!!!']], array_column($answers, 'rows'));
    }

    /**
     * @param list<list<string>> $lines
     */
    private static function row(string $picture, string $name, array $lines): string
    {
        return PickRow::html('brand', $picture, $name, $lines);
    }

    /**
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private static function scannerBrands(array $names): array
    {
        $brands = array_map(static fn (string $name): array => ['value' => 'id of ' . $name, 'text' => $name, 'count' => 1, 'logo' => null, 'eanPrefix' => '', 'loose' => SearchText::withoutPunctuation([$name])], $names);

        return ['groups' => [], 'brands' => true, 'found' => $brands, 'searchTakes' => 10];
    }

    /**
     * With a mouse the list takes the room under it (`max-height` in _tom-select.scss): 200 px showed two puzzles above the
     * card while the window was half empty. Measured when it opens and when the window changes, never while somebody types
     */
    public function testTheListTakesTheRoomUnderIt(): void
    {
        [$much, $some, $little, $window, $upwards, $narrow, $scanner] = $this->rooms([
            ['window' => 862, 'top' => 359, 'under' => 40, 'resizedTo' => 660],
            ['window' => 862, 'top' => 580, 'under' => 40],
            ['window' => 600, 'top' => 500],
            ['window' => 862, 'top' => 347, 'fieldsEnd' => 618],
            ['window' => 862, 'top' => 500, 'field' => 704],
            ['window' => 640, 'top' => 277, 'bar' => 56],
            ['window' => 862, 'top' => 347, 'fieldsEnd' => 618, 'scanner' => true],
        ]);

        self::assertSame(['350px', '353px'], [$much['opened'], $much['typed']], 'at most 24rem, and the end in the middle of a row');
        self::assertSame(1, $much['reads'], 'one look when it opens');
        self::assertSame('278px', $much['resized']);
        self::assertSame($much['resized'], $much['closed'], 'a closed list does not look at the window');
        self::assertSame(['200px', '274px'], [$some['opened'], $some['typed']], 'the line under the rows goes with the card there');
        self::assertSame(['', ''], [$little['opened'], $little['typed']], 'the 200 px it always had');
        self::assertSame('263px', $window['typed'], 'where the fields of a window end');
        self::assertSame('263px', $scanner['typed'], 'and those of the scanner\'s sheet: its buttons cut the card');
        self::assertSame('', $upwards['typed'], 'a list over its field has its own height');
        self::assertSame('278px', $narrow['typed'], 'above the bar at the end of a narrow window');
    }

    /**
     * Rows of 75 px under a card that covers 83: 293 px end at the edge of the third row, and nothing said that more follow
     */
    public function testAListThatGoesOnEndsInsideARowAndOneThatFitsIsNotCut(): void
    {
        [$more, $all, $lower] = $this->rooms([['window' => 660, 'top' => 359], ['window' => 660, 'top' => 359, 'rows' => 2], ['window' => 650, 'top' => 359, 'found' => 63]]);

        self::assertSame('278px', $more['typed'], 'the third row is seen to its middle');
        self::assertSame('293px', $all['typed'], 'at most: with two rows the list is as low as they are');
        self::assertSame('246px', $lower['typed'], 'by the rows that are found, not by those the list began with');
    }

    public function testTheRowTheArrowsGoToIsNeverUnderTheCard(): void
    {
        [$tall, $low] = $this->rooms([['window' => 862, 'top' => 359, 'downs' => 11], ['window' => 600, 'top' => 500, 'downs' => 11]]);

        // The card, the white above it and the list's own padding under it: 64 + 9 + 5
        self::assertCount(11, $tall['ends']);
        self::assertSame([359 + 353 - 78, 500 + 200 - 78], [max(0, ...$tall['ends']), max(0, ...$low['ends'])]);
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
     * @param list<array<string, int|bool>> $rooms
     * @return list<array{opened: string, typed: string, reads: int, ends: list<int>, resized: null|string, closed: string}>
     */
    private function rooms(array $rooms): array
    {
        /** @var list<array{opened: string, typed: string, reads: int, ends: list<int>, resized: null|string, closed: string}> $answers */
        $answers = $this->answers($rooms);

        return $answers;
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
