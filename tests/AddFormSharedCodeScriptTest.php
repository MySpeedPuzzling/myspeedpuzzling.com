<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A scanned code the catalogue has on another puzzle than the one in the player's hands (brands reuse codes): the
 * found puzzle can be turned down, a typed new puzzle is never thrown away, the code stays with the player's puzzle.
 */
final class AddFormSharedCodeScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/add-form-lists-harness.mjs';
    private const string CODE = '4005556142132';
    private const string BRAND = '018d0001-0000-0000-0000-000000000001';
    private const string FOUND = '018d0003-0000-0000-0000-000000000001';
    private const string SECOND = '018d0003-0000-0000-0000-000000000002';
    private const string TYPED = 'Dunster, Somerset';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testBeforeTheFixAScanThrowsTheTypedPuzzleAway(): void
    {
        [, , $scanned] = $this->steps([['brand' => self::BRAND], ['puzzle' => self::TYPED], ['scan' => self::CODE]], switchedOn: false);

        self::assertSame(self::FOUND, $scanned['puzzle']);
        self::assertSame('', $scanned['ean']);
        self::assertNull($scanned['panel']);
    }

    public function testTheFoundPuzzleIsChosenAsBeforeWithAQuietWayOut(): void
    {
        [$scanned, $turnedDown, $typed] = $this->steps([['scan' => self::CODE], ['tap' => 'notThis'], ['puzzle' => self::TYPED]]);

        self::assertSame(self::FOUND, $scanned['puzzle']);
        self::assertSame('shared-code-found', $scanned['panel']);

        self::assertSame('', $turnedDown['puzzle']);
        self::assertSame(self::BRAND, $turnedDown['brand']);
        self::assertSame(self::CODE, $turnedDown['ean']);
        self::assertTrue($turnedDown['puzzleFocused'], 'focused within the tap - a phone opens its keyboard');
        self::assertIsArray($turnedDown['options']);
        self::assertNotContains(self::FOUND, $turnedDown['options']);

        self::assertSame(self::TYPED, $typed['puzzle']);
        self::assertSame(self::CODE, $typed['ean']);
        self::assertTrue($typed['newPuzzleShown']);
        self::assertSame('shared-code-kept', $typed['panel']);
    }

    public function testTheWayOutCanBeTakenBack(): void
    {
        [, , $back] = $this->steps([['scan' => self::CODE], ['tap' => 'notThis'], ['tap' => 'backTo']]);

        self::assertSame(self::FOUND, $back['puzzle']);
        self::assertFalse($back['newPuzzleShown']);
        self::assertSame('shared-code-found', $back['panel'], 'and can be turned down again');
    }

    public function testATypedNewPuzzleKeepsItsNameAndGetsTheCode(): void
    {
        $start = [['brand' => self::BRAND], ['puzzle' => self::TYPED], ['scan' => self::CODE]];
        [, , $scanned, $kept] = $this->steps([...$start, ['tap' => 'keepMine']]);

        self::assertSame(self::TYPED, $scanned['puzzle']);
        self::assertSame(self::CODE, $scanned['ean']);
        self::assertTrue($scanned['newPuzzleShown']);
        self::assertSame('shared-code-new-puzzle', $scanned['panel']);
        self::assertSame(self::TYPED, $kept['puzzle']);
        self::assertSame('Kept', $kept['panelText']);

        [, , , $taken] = $this->steps([...$start, ['row' => self::FOUND]]);
        self::assertSame(self::FOUND, $taken['puzzle']);
        self::assertSame('shared-code-taken', $taken['panel']);

        [, , , , $back] = $this->steps([...$start, ['row' => self::FOUND], ['tap' => 'backTo']]);
        self::assertSame(self::TYPED, $back['puzzle'], 'a wrong tap gives the typed name back');
        self::assertSame(self::CODE, $back['ean']);
    }

    public function testTheCrossOnTheFoundPuzzleKeepsTheCodeToo(): void
    {
        [, $cleared, $typed, $clearedAgain] = $this->steps([['scan' => self::CODE], ['clear' => 'puzzle'], ['puzzle' => self::TYPED], ['clear' => 'puzzle']]);

        self::assertSame(self::CODE, $cleared['ean']);
        self::assertSame('shared-code-rejected', $cleared['panel']);
        self::assertTrue($cleared['puzzleFocused'], 'ready for the name');
        self::assertSame('shared-code-kept', $typed['panel']);
        self::assertSame('shared-code-rejected', $clearedAgain['panel'], 'no promise about a puzzle that is gone');
    }

    /**
     * The code is right, the puzzle is not: whatever was tapped before, another puzzle or a new one stays possible
     */
    public function testATypedNameCanStillBeSwappedForAnotherPuzzle(): void
    {
        $start = [['brand' => self::BRAND], ['puzzle' => self::TYPED], ['scan' => self::CODE]];

        foreach ([[], [['tap' => 'keepMine']], [['row' => self::FOUND]], [['row' => self::FOUND], ['tap' => 'backTo']]] as $tapped) {
            $steps = $this->steps([...$start, ...$tapped, ['clear' => 'puzzle'], ['puzzle' => 'Another name']]);
            [$cleared, $renamed] = array_slice($steps, -2);

            self::assertSame('shared-code-rejected', $cleared['panel']);
            self::assertSame(self::CODE, $cleared['ean']);
            self::assertSame('Another name', $renamed['puzzle']);
            self::assertSame(self::CODE, $renamed['ean']);
            self::assertSame('shared-code-kept', $renamed['panel']);
        }
    }

    public function testTheTurnedDownPuzzleIsFoundByAnotherScan(): void
    {
        [$found, $turnedDown, $again] = $this->steps([['scan' => self::CODE], ['tap' => 'notThis'], ['scan' => self::CODE]]);

        self::assertSame('', $turnedDown['puzzle']);
        self::assertNotSame('', $again['puzzle']);
        self::assertSame($found['puzzle'], $again['puzzle']);
        self::assertSame('shared-code-found', $again['panel']);
    }

    public function testAnotherExistingPuzzleGetsTheCodeProposed(): void
    {
        $other = '018d0003-0000-0000-0000-0000000000aa';
        [, , $picked, $cleared] = $this->steps([['scan' => self::CODE], ['tap' => 'notThis'], ['puzzle' => $other], ['clear' => 'puzzle']]);

        self::assertSame($other, $picked['puzzle']);
        self::assertSame('shared-code-proposed', $picked['panel']);
        self::assertSame('shared-code-rejected', $cleared['panel'], 'and can be changed again');
    }

    /**
     * The question left open, the player picks in the form itself
     */
    public function testTheQuestionLeftOpenStillKeepsTheCode(): void
    {
        [, , $typed] = $this->steps([['scan' => self::CODE], ['brand' => self::BRAND], ['puzzle' => self::TYPED]], several: true);

        self::assertSame(self::TYPED, $typed['puzzle']);
        self::assertSame(self::CODE, $typed['ean']);
        self::assertSame('shared-code-kept', $typed['panel']);
    }

    public function testAnotherBrandKeepsTheCodeToo(): void
    {
        [, $noBrand, $typed] = $this->steps([['scan' => self::CODE], ['clear' => 'brand'], ['puzzle' => self::TYPED]]);

        self::assertSame(self::CODE, $noBrand['ean']);
        self::assertIsString($noBrand['panelText']);
        self::assertStringStartsWith('Choose brand', $noBrand['panelText']);
        self::assertSame(self::CODE, $typed['ean']);
    }

    public function testAPuzzleChosenBeforeIsNotSavedUnderAnOpenQuestion(): void
    {
        [, $scanned] = $this->steps([['brand' => self::BRAND], ['puzzle' => self::FOUND], ['scan' => self::CODE]], several: true, skip: 1);

        self::assertSame('', $scanned['puzzle'] ?? '');
        self::assertSame('shared-code-several', $scanned['panel']);
        self::assertFalse($scanned['panelInMessage'], 'The question stands after the notice of the scanner, not in its words.');
    }

    public function testTheRepairedCodeIsKeptNotTheMisread(): void
    {
        [, $turnedDown] = $this->steps([['scan' => '4005556142139'], ['tap' => 'notThis']], correctedEan: self::CODE);

        self::assertSame(self::CODE, $turnedDown['ean']);
    }

    /**
     * On a slow phone the brand's list comes seconds after the answer
     */
    public function testATapCountsBeforeTheBrandsListIsHere(): void
    {
        [, , , $taken] = $this->steps([['brand' => self::BRAND], ['puzzle' => self::TYPED], ['scan' => self::CODE], ['row' => self::FOUND]], listDelayMs: 1800);
        self::assertSame(self::FOUND, $taken['puzzle']);
        self::assertSame('shared-code-taken', $taken['panel']);

        [, $picked, , $later] = $this->steps([['scan' => self::CODE], ['row' => self::FOUND], ['wait' => 'list'], ['wait' => 'list']], several: true, listDelayMs: 1800);
        self::assertSame(self::FOUND, $picked['puzzle']);
        self::assertSame(self::FOUND, $later['puzzle'], 'the list coming later changes nothing');
        self::assertSame('shared-code-found', $later['panel']);
    }

    public function testACodeOnManyPuzzlesShowsTheFirstFive(): void
    {
        [$scanned, $all] = $this->steps([['scan' => self::CODE], ['tap' => 'showAll']], several: true, more: 10);

        self::assertSame(5, $scanned['rows']);
        self::assertSame(12, $all['rows']);
    }

    public function testSeveralPuzzlesAreShownWithAWayOut(): void
    {
        [$scanned, $turnedDown] = $this->steps([['scan' => self::CODE], ['tap' => 'none']], several: true);

        self::assertNull($scanned['puzzle'], 'nothing chosen yet');
        self::assertSame('shared-code-several', $scanned['panel']);
        self::assertSame(self::BRAND, $turnedDown['brand']);
        self::assertSame(self::CODE, $turnedDown['ean']);
        self::assertTrue($turnedDown['puzzleFocused']);
        self::assertSame([], $turnedDown['options'], 'neither comes back with the brand list');

        [, $picked] = $this->steps([['scan' => self::CODE], ['row' => self::FOUND]], several: true);
        self::assertSame(self::FOUND, $picked['puzzle']);
    }

    public function testAnotherScanForgetsTheLastOne(): void
    {
        [, , $again] = $this->steps([['scan' => self::CODE], ['tap' => 'notThis'], ['scan' => self::CODE]]);

        self::assertSame(self::FOUND, $again['puzzle']);
        self::assertSame('shared-code-found', $again['panel']);
        self::assertSame(1, $again['panels']);
    }

    /**
     * @param list<array<string, string>> $steps
     * @return list<array<string, mixed>>
     */
    private function steps(array $steps, bool $several = false, bool $switchedOn = true, null|string $correctedEan = null, int $more = 0, int $skip = 0, int $listDelayMs = 0): array
    {
        $puzzle = static fn (string $id, string $name): array => [
            'id' => $id, 'name' => $name, 'brandId' => self::BRAND, 'brandName' => 'Ravensburger',
            'option' => ['value' => $id, 'text' => "<div>{$name}</div>", 'name' => $name, 'piecesCount' => 500],
        ];
        $puzzles = [$puzzle(self::FOUND, 'A License to Life'), ...($several ? [$puzzle(self::SECOND, 'Another')] : [])];

        for ($i = 0; $i < $more; $i++) {
            $puzzles[] = $puzzle(sprintf('018d0003-0000-0000-0000-0000000001%02d', $i), "Puzzle {$i}");
        }

        $answer = ['status' => 200, 'body' => ['puzzles' => $puzzles, 'brands' => [['id' => self::BRAND, 'name' => 'Ravensburger']], 'correctedEan' => $correctedEan]];

        $facts = ScriptHarnessProcess::run(self::HARNESS, [
            'name' => 'shared code',
            'page' => ['scanner' => true, 'sharedCode' => $switchedOn],
            'puzzleResults' => array_column($puzzles, 'option'),
            'eanAnswers' => [$answer, $answer],
            'steps' => $steps,
            'puzzleDelayMs' => $listDelayMs,
        ]);

        self::assertIsArray($facts);
        self::assertSame([], $facts['consoleErrors']);
        self::assertIsArray($facts['steps']);

        /** @var list<array<string, mixed>> $result */
        $result = $facts['steps'];

        return array_slice($result, $skip);
    }
}
