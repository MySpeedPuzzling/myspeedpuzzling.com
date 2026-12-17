<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/collections/types-and-look.md "Library page" - the real controller of the library's order
 * (assets/controllers/library_order_controller.js, real Stimulus, SortableJS stubbed) in jsdom
 * (tests/library-order-harness.mjs). What the server does with an order: ReorderCollectionsHandlerTest.
 */
final class LibraryOrderScriptTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private static array $facts;

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/library-order-harness.mjs']);
        $process->setInput('["moves", "loading", "edges", "refused", "queued", "failedInHand"]');
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testMoveUpSavesTheWholeOrderAndSaysTheNewPlace(): void
    {
        self::assertSame([
            'ends' => ['firstUp' => true, 'lastDown' => true, 'middle' => false],
            'order' => ['a', 'main', 'b', 'c'],
            'announced' => 'Name of a: place 1 of 4',
            'focused' => 'a',
            'firstUpNow' => true,
            'post' => [['url' => '/en/collections-order', 'order' => ['a', 'main', 'b', 'c'], 'token' => 'tok', 'redirect' => 'manual', 'keepalive' => true]],
            'toasts' => [],
            // The keyboard's way needs no drag and drop library
            'sortables' => 0,
        ], self::$facts['moves']);
    }

    public function testTheLibraryLoadsOnlyWhenRowsCanBeDragged(): void
    {
        self::assertSame([
            'atFirst' => 0,
            'afterTouch' => 0,
            'afterMouse' => 1,
            'on' => ['on' => true, 'label' => 'Done'],
            'off' => ['on' => false, 'label' => 'Reorder'],
            'count' => 1,
            // The handle alone, at once: no long press, so the rest of the row scrolls the page
            'options' => ['handle' => '[data-library-handle]', 'draggable' => '[data-collection]', 'delay' => 0, 'forceFallback' => true],
            // Nothing stays behind in a copy of the page
            'left' => ['reordering' => false, 'destroyed' => 2],
        ], self::$facts['loading']);
    }

    public function testALongListScrollsAtTheEdgesOfWhatIsSeen(): void
    {
        self::assertSame([
            'up' => [true, true, false],
            'down' => [false, true, true],
            'reached' => true,
            'upWithoutTheBar' => [true, false],
        ], self::$facts['edges']);
    }

    /**
     * Refused, signed out meanwhile (a redirect) or offline: back to the last order the server took, and it says so
     */
    public function testAFailedSavePutsTheRowsBackAndSaysSo(): void
    {
        $back = ['order' => ['a', 'main', 'b', 'c'], 'toasts' => [['message' => 'Not saved', 'type' => 'error']], 'said' => '', 'firstUp' => true];

        self::assertSame(['forbidden' => $back, 'redirect' => $back, 'offline' => $back], self::$facts['refused']);
    }

    public function testOneRequestAtATimeAlwaysWithTheNewestOrder(): void
    {
        self::assertSame([
            'whileWaiting' => 1,
            'second' => ['b', 'c', 'a', 'main'],
            'count' => 2,
            'order' => ['b', 'c', 'a', 'main'],
            // The first one failed, the next one carried the whole list: nothing to tell
            'toasts' => [],
        ], self::$facts['queued']);
    }

    public function testNothingMovesUnderAFingerThatHoldsARow(): void
    {
        self::assertSame(['inHand' => ['c', 'main', 'a', 'b'], 'after' => ['main', 'a', 'b', 'c'], 'toasts' => 1, 'posts' => 1], self::$facts['failedInHand']);
    }
}
