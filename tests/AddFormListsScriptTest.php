<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The add form fetches its brand and "Competition / event" lists after the page has drawn (AddFormPickerListsTest for
 * the server side). The add form must never break: what the pickers hold, show and send before the lists arrive, once
 * they are here and when they cannot be had - the real controllers and the real Tom Select in jsdom
 * (tests/add-form-lists-harness.mjs).
 */
final class AddFormListsScriptTest extends TestCase
{
    private const string RAVENSBURGER = '018d0001-0000-0000-0000-000000000001';
    private const string PUZZLE = '018d0003-0000-0000-0000-000000000001';
    private const string EVENT = '018d0041-0000-0000-0000-000000000021';
    private const string SERIES = 'series:018d0040-0000-0000-0000-000000000001';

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
     * Leaving the field (createOnBlur) and a puzzle name typed right after: the brand it names takes the typed brand's
     * place once the list is here, the typed puzzle name stays
     */
    public function testABrandLeftBeforeTheListAndAPuzzleTypedMeanwhile(): void
    {
        $blurred = $this->scenario(['name' => 'blur', 'brandDelayMs' => 1500, 'typeBrand' => 'ravensbur', 'blur' => true, 'waitForListsMs' => 1800]);

        self::assertSame('ravensbur', $blurred['brandValueRightAfterBlur']);
        self::assertSame(self::RAVENSBURGER, $blurred['brandValue']);
        self::assertFalse($blurred['newPuzzleShown'], 'an existing brand: its puzzles, no new-puzzle fields');

        $facts = $this->scenario(['name' => 'puzzle-early', 'brandDelayMs' => 2000, 'typeBrand' => 'ravensbur', 'enter' => true, 'typePuzzle' => 'My new one', 'waitForListsMs' => 2500]);

        self::assertSame('My new one', $facts['puzzleRightAfterTyping']);
        self::assertSame(['brand' => self::RAVENSBURGER, 'puzzle' => 'My new one', 'competition' => ''], $facts['sent']);
        self::assertTrue($facts['newPuzzleShown'], 'a new puzzle of an existing brand');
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
     * @param array<string, mixed> $facts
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
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/add-form-lists-harness.mjs']);
        $process->setInput(json_encode([$scenario], JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $results);

        return $results[0];
    }
}
