<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A scanned code of a box in the add form (docs/features/multi-box/README.md "The add form"): the question shows the
 * box, and a new puzzle is asked whether it comes in one box with others only when something points to it.
 */
final class AddFormBoxScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/add-form-lists-harness.mjs';
    private const string CODE = '4005556174904';
    private const string BRAND = '018d0001-0000-0000-0000-000000000001';
    private const string FIRST = '018d0003-0000-0000-0000-000000000001';
    private const string SECOND = '018d0003-0000-0000-0000-000000000002';
    private const string THIRD = '018d0003-0000-0000-0000-000000000003';
    private const string TYPED = 'Harbour at Dusk';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testTheQuestionShowsTheBoxAndATapPicksItsPuzzle(): void
    {
        [$asked, $picked] = $this->steps([['scan' => self::CODE], ['row' => self::SECOND]], boxed: [self::FIRST, self::SECOND]);

        self::assertNull($asked['puzzle'], 'nothing is chosen for the player');
        self::assertIsString($asked['panelText']);
        self::assertStringStartsWith('Which of the box?', $asked['panelText']);
        self::assertStringEndsWith('None', $asked['panelText'], 'the way out stays');
        self::assertIsArray($asked['box']);
        self::assertSame('Happy <img src=x> Days2 puzzles', $asked['box']['head']);
        self::assertSame(0, $asked['box']['injected']);
        self::assertSame([
            ['id' => self::FIRST, 'text' => 'Puzzle 101:23:45', 'says' => null, 'next' => false],
            ['id' => self::SECOND, 'text' => 'Puzzle 2', 'says' => null, 'next' => false],
        ], $asked['box']['tiles']);
        self::assertSame(self::SECOND, $picked['puzzle']);
    }

    public function testAPuzzleOutsideTheBoxStandsUnderIt(): void
    {
        [$asked, $picked] = $this->steps([['scan' => self::CODE], ['row' => self::THIRD]], boxed: [self::FIRST, self::SECOND], found: 3);

        self::assertIsString($asked['panelText']);
        self::assertStringStartsWith('Several 3', $asked['panelText']);
        self::assertSame(3, $asked['rows']);
        self::assertIsArray($asked['box']);
        self::assertIsArray($asked['box']['tiles']);
        self::assertCount(2, $asked['box']['tiles']);
        self::assertSame(self::THIRD, $picked['puzzle']);
    }

    public function testABoxOfNumbersMarksTheNextDay(): void
    {
        [$asked] = $this->steps([['scan' => self::CODE]], boxed: [self::FIRST, self::SECOND], pictures: false);

        self::assertIsArray($asked['box']);
        self::assertSame([
            ['id' => self::FIRST, 'text' => '1', 'says' => 'Puzzle 1, Solved, 01:23:45', 'next' => false],
            ['id' => self::SECOND, 'text' => '2', 'says' => 'Puzzle 2', 'next' => true],
        ], $asked['box']['tiles']);
    }

    public function testANewPuzzleOfTheBoxIsAskedInOneLine(): void
    {
        [$asked, , $typed, $otherCode, $sameAgain] = $this->steps([
            ['scan' => self::CODE],
            ['tap' => 'none'],
            ['puzzle' => self::TYPED],
            ['ean' => '4005556000005'],
            ['ean' => '0' . self::CODE],
        ], boxed: [self::FIRST, self::SECOND]);

        self::assertFalse($asked['sameBoxSent']);
        self::assertSame('In the box Happy <img src=x> Days', $typed['sameBox']);
        self::assertTrue($typed['sameBoxSent']);
        self::assertNull($otherCode['sameBox'], 'another barcode is another box');
        self::assertFalse($otherCode['sameBoxSent']);
        self::assertNotNull($sameAgain['sameBox']);
    }

    public function testATypedPuzzleThatGetsTheCodeOfAnotherIsAskedToo(): void
    {
        $steps = [['brand' => self::BRAND], ['puzzle' => self::TYPED], ['scan' => self::CODE]];
        [, $before, $scanned] = $this->steps($steps, found: 1);
        [, , $toldApart] = $this->steps($steps, found: 1, separate: true);

        self::assertNull($before['sameBox']);
        self::assertSame('With Puzzle 1', $scanned['sameBox']);
        self::assertNull($toldApart['sameBox'], 'a moderator said separate boxes - nobody is asked again');
    }

    public function testACodeTypedIntoItsFieldShowsTheLineAndNothingElse(): void
    {
        $naming = [['brand' => self::BRAND], ['puzzle' => self::TYPED]];
        [, $before, $half, $wrong, $typed, $left, $again] = $this->steps([
            ...$naming,
            ['ean' => '400555617490'],
            ['ean' => '4005556174905'],
            ['ean' => self::CODE],
            ['leaveEan' => 'yes'],
            ['ean' => '0' . self::CODE, 'leaveEan' => 'yes'],
        ], found: 1);

        foreach ([$before, $half, $wrong] as $step) {
            self::assertNull($step['sameBox']);
            self::assertSame([], $step['lookups'], 'only a complete number that can be right is looked up');
        }

        self::assertSame('With Puzzle 1', $typed['sameBox']);
        self::assertTrue($typed['sameBoxSent']);
        self::assertSame(self::CODE, $typed['ean']);
        self::assertSame($before['puzzle'], $typed['puzzle']);
        self::assertSame($before['brand'], $typed['brand']);
        self::assertNull($typed['panel'], 'no puzzle is offered');
        self::assertNull($typed['message']);
        self::assertSame($typed['lookups'], $left['lookups']);
        self::assertSame($typed['lookups'], $again['lookups'], 'one question per number');
        self::assertIsArray($typed['lookups']);
        self::assertSame(['/en/puzzle-by-ean-search/' . self::CODE . '?quiet=1'], $typed['lookups']);
        self::assertSame('0' . self::CODE, $again['ean']);
        self::assertSame('With Puzzle 1', $again['sameBox']);
    }

    public function testACodeThatSaysNothingLeavesTheFormAsItIs(): void
    {
        $steps = [['brand' => self::BRAND], ['puzzle' => self::TYPED], ['ean' => self::CODE], ['leaveEan' => 'yes']];
        $answers = ['no puzzle has it' => ['status' => 200, 'body' => ['puzzles' => [], 'brands' => []]], 'no connection' => ['network' => true], 'an error' => ['status' => 500, 'body' => []], 'a page' => ['status' => 200, 'html' => true]];

        foreach ($answers as $what => $answer) {
            [, $before, , $left] = $this->steps($steps, answer: $answer);

            self::assertIsArray($left['lookups']);
            self::assertCount(1, $left['lookups'], $what);
            self::assertSame([...$before, 'ean' => self::CODE, 'lookups' => $left['lookups'], 'puzzleFocused' => $left['puzzleFocused']], $left, $what);
        }

        [, , $apart] = $this->steps($steps, found: 1, separate: true);
        self::assertNull($apart['sameBox'], 'separate boxes');
    }

    #[DataProvider('names')]
    public function testANameMaySayThereAreMore(string $name, bool $asked): void
    {
        [, $typed, $existing] = $this->steps([['brand' => self::BRAND], ['puzzle' => $name], ['puzzle' => self::FIRST]], found: 1);

        self::assertSame($asked ? 'With others' : null, $typed['sameBox']);
        self::assertNull($existing['sameBox'], 'an existing puzzle is never asked');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
    {
        yield 'pieces' => ['Happy Days 4 x 500', true];
        yield 'x sign' => ['Happy Days 4×500', true];
        yield 'one of' => ['Christmas Village 2 of 4', true];
        yield 'in one' => ['Sweets 3 in 1', true];
        yield 'plain' => [self::TYPED, false];
        yield 'a year' => ['Christmas 2026', false];
        yield 'a size' => ['Map 1000 pieces', false];
        yield 'words' => ['Best of 1980', false];
    }

    /**
     * @param list<array<string, string>> $steps
     * @param list<string> $boxed
     * @param null|array<string, mixed> $answer
     * @return list<array<string, mixed>>
     */
    private function steps(array $steps, array $boxed = [], int $found = 2, bool $pictures = true, bool $separate = false, null|array $answer = null): array
    {
        $ids = array_slice([self::FIRST, self::SECOND, self::THIRD], 0, $found);
        $puzzles = array_map(static fn (string $id): array => [
            'id' => $id, 'name' => 'Puzzle ' . (int) substr($id, -2), 'brandId' => self::BRAND, 'brandName' => 'Ravensburger',
            'option' => ['value' => $id, 'text' => '<div>Puzzle</div>', 'name' => 'Puzzle ' . (int) substr($id, -2), 'piecesCount' => 500],
        ], $ids);
        $body = ['puzzles' => $puzzles, 'brands' => [['id' => self::BRAND, 'name' => 'Ravensburger']], 'correctedEan' => null];

        if ($boxed !== []) {
            $body['boxes'] = [[
                'id' => '018d0002-0000-0000-0000-000000000001', 'name' => 'Happy <img src=x> Days', 'count' => '2 puzzles', 'pictures' => $pictures, 'wholes' => [],
                'puzzles' => array_map(static fn (string $id): array => [
                    'id' => $id, 'name' => 'Puzzle ' . (int) substr($id, -2), 'label' => null, 'number' => (string) (int) substr($id, -2),
                    'image' => null, 'solved' => $id === self::FIRST, 'time' => $id === self::FIRST ? '01:23:45' : null,
                ], $boxed),
            ]];
        }

        if ($separate) {
            $body['separateBoxes'] = true;
        }

        $facts = ScriptHarnessProcess::run(self::HARNESS, [
            'name' => 'shared code',
            'page' => ['scanner' => true, 'sharedCode' => true],
            'puzzleResults' => array_column($puzzles, 'option'),
            'eanAnswers' => [$answer ?? ['status' => 200, 'body' => $body]],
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
