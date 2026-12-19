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
        [, , $back] = $this->steps([['scan' => self::CODE], ['tap' => 'notThis'], ['tap' => 'undo']]);

        self::assertSame(self::FOUND, $back['puzzle']);
        self::assertFalse($back['newPuzzleShown']);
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
        self::assertSame('Kept ' . self::CODE, $kept['panelText']);

        [, , , $taken] = $this->steps([...$start, ['row' => self::FOUND]]);
        self::assertSame(self::FOUND, $taken['puzzle']);
        self::assertNull($taken['panel']);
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
    private function steps(array $steps, bool $several = false, bool $switchedOn = true): array
    {
        $puzzle = static fn (string $id, string $name): array => [
            'id' => $id, 'name' => $name, 'brandId' => self::BRAND, 'brandName' => 'Ravensburger',
            'option' => ['value' => $id, 'text' => "<div>{$name}</div>", 'name' => $name, 'piecesCount' => 500],
        ];
        $puzzles = [$puzzle(self::FOUND, 'A License to Life'), ...($several ? [$puzzle(self::SECOND, 'Another')] : [])];
        $answer = ['status' => 200, 'body' => ['puzzles' => $puzzles, 'brands' => [['id' => self::BRAND, 'name' => 'Ravensburger']]]];

        $facts = ScriptHarnessProcess::run(self::HARNESS, [
            'name' => 'shared code',
            'page' => ['scanner' => true, 'sharedCode' => $switchedOn],
            'puzzleResults' => array_column($puzzles, 'option'),
            'eanAnswers' => [$answer, $answer],
            'steps' => $steps,
        ]);

        self::assertIsArray($facts);
        self::assertSame([], $facts['consoleErrors']);
        self::assertIsArray($facts['steps']);

        /** @var list<array<string, mixed>> $result */
        $result = $facts['steps'];

        return $result;
    }
}
