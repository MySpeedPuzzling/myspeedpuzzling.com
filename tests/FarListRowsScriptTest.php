<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A very long list in the Android app leaves its rows out of sight undrawn (docs/design-system/long-lists.md "The place in a list"):
 * assets/far_list_rows.js with the real controller of the list in jsdom (tests/far-list-rows-harness.mjs).
 *
 * @phpstan-type Step array{sheets: list<string>, asked: int}
 * @phpstan-type Facts array{usual: Step, grown: Step, further: Step, left: Step, leftAgain: Step, back: Step, keyboard: Step, letters: Step, another: Step, notAsking: Step, filtered: Step, several: Step, inItsPlace: Step, table: Step, beforeReader: Step, readerOn: Step, moreWithReader: Step, sameListAfterwards: Step, nextPage: Step, reached: int, sent: list<string>, pages: list<string>}
 */
final class FarListRowsScriptTest extends TestCase
{
    public function testAVeryLongListKeepsTheHeightOfEveryRow(): void
    {
        $facts = $this->facts('native-app platform-android', 'off');
        $sheet = static fn (int $rows, int $last, int $height, string $list = 'solo-a'): string => "{$rows} [data-far-rows=\"{$list}\"] > #solved-{$last}:not(:focus-within) { content-visibility: auto; contain-intrinsic-size: auto {$height}px; }";
        $opened = [$sheet(210, 210, 88), $sheet(10, 220, 88)];

        self::assertSame(['sheets' => [], 'asked' => 0], $facts['usual'], '200 rows are a usual list.');
        self::assertSame(['sheets' => [$opened[0]], 'asked' => 210], $facts['grown'], 'Without its padding, which the browser adds itself. Never the row whose list behind the dots is open: it would be cut off at the row.');
        self::assertSame(['sheets' => $opened, 'asked' => 10], $facts['further'], 'Only the new rows are read and styled.');
        self::assertSame([...$opened, $sheet(220, 220, 118)], $facts['left']['sheets'], 'The heights it is left with.');
        self::assertSame($facts['left']['sheets'], $facts['leftAgain']['sheets'], 'A row that is not drawn is a hair lower: no new rules each time.');
        self::assertSame(0, $facts['back']['asked'], 'Nothing is measured while the list comes back.');
        self::assertSame(0, $facts['keyboard']['asked'], 'The same width: every height is still true.');
        self::assertSame([$sheet(220, 220, 148)], $facts['letters']['sheets']);

        // The same puzzles in somebody else's list have heights of their own, a list that does not ask has none
        self::assertSame(['sheets' => [$sheet(220, 220, 148), $sheet(210, 210, 148, 'solo-b')], 'asked' => 210], $facts['another']);
        self::assertSame(0, $facts['notAsking']['asked']);
        self::assertSame([$sheet(220, 220, 148)], $facts['filtered']['sheets']);

        // solo-a was used longest ago: it has no rules any more, and a real table adds none
        $kept = [$sheet(210, 210, 148, 'solo-b'), $sheet(210, 210, 148, 'solo-c')];
        self::assertSame([...$kept, $sheet(210, 210, 148, 'solo-d')], $facts['several']['sheets'], 'The three used last.');
        self::assertSame([...$kept, $sheet(210, 210, 148, 'pair-d')], $facts['inItsPlace']['sheets'], 'Pairs in the place of solo results push nobody out.');
        self::assertSame(['sheets' => $facts['inItsPlace']['sheets'], 'asked' => 0], $facts['table']);
    }

    /**
     * TalkBack fell silent over rows that are not drawn
     */
    public function testAScreenReaderHasEveryRowDrawn(): void
    {
        $facts = $this->facts('native-app platform-android', 'off');

        self::assertNotSame([], $facts['beforeReader']['sheets']);
        self::assertSame(['sheets' => [], 'asked' => 0], $facts['readerOn'], 'Switched on while the list stands: at once, also for the lists kept for Back.');
        self::assertSame(['sheets' => [], 'asked' => 0], $facts['moreWithReader']);
        self::assertSame(['sheets' => [], 'asked' => 0], $facts['sameListAfterwards'], 'Off again counts from the next page.');
        self::assertCount(1, $facts['nextPage']['sheets']);
        self::assertSame(230, $facts['reached'], 'Off says nothing about a keyboard or switches: every row can be reached.');
    }

    /**
     * It says something about a person's health: nothing that leaves the page, and nothing in it that could be kept or read, tells it
     */
    public function testWhetherAScreenReaderIsOnStaysInThePage(): void
    {
        $off = $this->facts('native-app platform-android', 'off');

        foreach (['on', null] as $reader) {
            $facts = $this->facts('native-app platform-android', $reader);
            self::assertNotSame([], $off['sent']);
            self::assertSame($off['sent'], $facts['sent'], 'The same requests, no beacon, no log.');
            self::assertSame($off['pages'], $facts['pages'], 'The same page at every step: no attribute, class or kept value.');
        }

        $files = new Process(['grep', '-rlE', 'mspScreenReader|msp:screen-reader', 'assets', 'templates', 'src', 'config'], dirname(__DIR__));
        $files->run();
        self::assertSame('assets/far_list_rows.js', trim($files->getOutput()), 'Nobody else asks for it.');
    }

    public function testNothingChangesOnTheWebOnTheIPhoneAndWhereNobodyKnowsAboutAScreenReader(): void
    {
        foreach ([['', null], ['native-app platform-ios', 'off'], ['native-app platform-android', null], ['native-app platform-android', 'on'], ['native-app platform-android', 'unknown']] as [$platform, $reader]) {
            $facts = $this->facts($platform, $reader);

            foreach (['usual', 'grown', 'further', 'left', 'back', 'letters', 'several', 'readerOn', 'moreWithReader'] as $step) {
                self::assertSame(['sheets' => [], 'asked' => 0], $facts[$step], "{$platform} {$reader} {$step}");
            }
        }
    }

    /**
     * @return Facts
     */
    private function facts(string $platform, null|string $reader): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/far-list-rows-harness.mjs']);
        $process->setInput(json_encode(['platform' => $platform, 'reader' => $reader], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var Facts $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
