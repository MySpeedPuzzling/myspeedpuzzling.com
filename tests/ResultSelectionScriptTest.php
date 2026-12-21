<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/my-data.md "Many at once: who solved them" - the real controller of the ticked results
 * (assets/controllers/result_selection_controller.js, real Stimulus) in jsdom: each result is on the page twice (table
 * and phone's list), both boxes follow one state and each id is posted once.
 */
final class ResultSelectionScriptTest extends TestCase
{
    public function testTickingShowsTheBarAndPostsEachResultOnce(): void
    {
        ['ticks' => $facts, 'links' => $links] = $this->scenarios(['ticks', 'links']);

        self::assertSame(self::state('', false), $facts['start']);
        self::assertSame(self::state('a'), $facts['one']);
        self::assertSame(self::state('abc'), $facts['range']);
        self::assertSame(self::state('ac'), $facts['without']);

        // A link opens its result until something is ticked - then it ticks
        self::assertTrue($links['opens']);
        self::assertTrue($links['prevented']);
        self::assertSame(self::state('ab'), $links['after']);
    }

    public function testOnAPhoneSelectStartsAndEndsIt(): void
    {
        ['phone' => $facts] = $this->scenarios(['phone']);

        self::assertSame(self::state('', true), $facts['choosing']);
        self::assertTrue($facts['prevented']);
        self::assertSame(self::state('a'), $facts['tapped']);
        self::assertSame(self::state('', false), $facts['done']);
    }

    public function testOnlyASavedChangeOrThePlayerClearsIt(): void
    {
        ['clears' => $facts] = $this->scenarios(['clears']);

        self::assertSame(self::state('abc'), $facts['all']);
        self::assertSame(self::state('abc'), $facts['modalOpen']);
        self::assertSame(self::state('abc'), $facts['inACell']);
        self::assertSame(self::state('abc'), $facts['afterRefusal']);
        self::assertSame(self::state('', false), $facts['saved']);
        self::assertSame(self::state('', false), $facts['escaped']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function state(string $ids, bool $selecting = true): array
    {
        return [
            'table' => $ids,
            'list' => $ids,
            'posted' => $ids,
            'bar' => $ids !== '',
            'count' => strlen($ids) . ' selected',
            'selecting' => $selecting,
        ];
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/result-selection-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
