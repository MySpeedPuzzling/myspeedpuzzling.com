<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The brand and puzzle pickers (assets/tom_select_create_option.js, realMatchesFirst): "Add as a new …" was the first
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

    public function testWithoutAMatchTheCardIsTheOnlyRowAndEnterCreates(): void
    {
        $result = $this->scenario(['options' => self::BRANDS, 'typed' => 'Zzyzx Puzzles', 'keys' => ['Enter']]);

        self::assertSame(['*+Zzyzx Puzzles'], $result['rows']);
        self::assertSame('Zzyzx Puzzles', $result['value']);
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

    public function testAPickerWithoutCreateIsLeftAlone(): void
    {
        $result = $this->scenario(['options' => self::BRANDS, 'create' => false, 'typed' => 'rav', 'keys' => ['Enter']]);

        self::assertSame(['*Ravensburger', 'Travel Puzzles', 'MyRavensburger'], $result['rows']);
        self::assertSame('Ravensburger', $result['picked']);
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
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/tom-select-create-option-harness.mjs']);
        $process->setInput(json_encode(['scenarios' => [$scenario]], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<array{rows: list<string>, lastRowIsCreate: bool, sticky: bool, value: string, picked: null|string}> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $results);

        return $results[0];
    }
}
