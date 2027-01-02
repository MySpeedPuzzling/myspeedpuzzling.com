<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A tablet or a phone is turned while a small window is open (tests/turned-windows-harness.mjs, the real controllers in jsdom).
 * WebKit often sends `resize` before the media query has its new answer, and nothing after it: every pair below is that order and
 * the other one, and both end in the same state.
 */
final class TurnedWindowsScriptTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $facts = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/turned-windows-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testTheCardIsASheetUprightAndStandsBesideThePersonOnItsSide(): void
    {
        self::assertSame($this->turns(beside: ['338px', '84px'], onATablet: [['592px', '84px'], ['192px', '284px']]), self::$facts['card']);
        self::assertSame([], self::$facts['errors']);
    }

    public function testSoDoesTheMenuOfAnEvent(): void
    {
        self::assertSame($this->turns(beside: ['30px', '124px'], onATablet: [['630px', '124px'], ['230px', '324px']]), self::$facts['menu']);
    }

    /**
     * @param array{string, string} $beside
     * @param array{array{string, string}, array{string, string}} $onATablet
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function turns(array $beside, array $onATablet): array
    {
        $popover = static fn (array $at): array => ['open' => true, 'sheet' => false, 'modal' => 'false', 'at' => $at];
        $sheet = ['open' => true, 'sheet' => true, 'modal' => 'true', 'at' => ['', '']];
        // Nobody is told that a window opened or closed, and a closed one listens to nothing
        $turn = static fn (array $before, array $after): array => ['before' => $before, 'after' => $after, 'told' => 0, 'listening' => 0];

        return [
            'upright' => array_fill(0, 2, $turn($popover($beside), $sheet)),
            'onItsSide' => array_fill(0, 2, $turn($sheet, $popover($beside))),
            // Wide both ways: no query changes
            'tablet' => [$turn($popover($onATablet[0]), $popover($onATablet[1]))],
        ];
    }
}
