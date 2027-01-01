<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * After a tap on "Show more" or "Show all" the focus stands on the first new row and a screen reader hears how many are
 * shown, whatever way the list grew (tests/show-more-harness.mjs, the real Stimulus).
 */
final class ShowMoreScriptTest extends TestCase
{
    /**
     * @param array<string, bool|string> $input
     */
    #[DataProvider('provideTaps')]
    public function testWhereTheFocusGoesAndWhatIsSaid(array $input, string $focus, null|string $ring, null|string $said): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/show-more-harness.mjs']);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        // Back where the reader stood; a list nobody tapped is left alone
        self::assertSame(['focus' => $focus, 'ring' => $ring, 'y' => $said === null ? 200 : 700, 'said' => $said], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * A leaderboard says what came and moves the focus by itself (leaderboards/_window_announcer.html.twig): only the page stands still
     */
    public function testALeaderboardOnlyKeepsItsPlace(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/show-more-harness.mjs']);
        $process->setInput(json_encode(['tap' => 'button', 'quiet' => true], JSON_THROW_ON_ERROR));
        $process->mustRun();

        self::assertSame(['focus' => '', 'ring' => null, 'y' => 700, 'said' => null], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * The other rows are in the page already: "Show 17 more" opens them and the focus goes to the first of them
     */
    public function testAShortListOpensTheRestOfItself(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/show-rest-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'activity' => ['a2 tap', 'ra-list is-expanded'],
            'people' => ['p2 keys', 'is-expanded'],
            // Two at a time, then the line folds the list again
            'pairs' => [[3, 'Show 1 more', false, 'i2 tap'], [4, 'Show fewer', true, 'i4 tap'], [4, 'Show fewer', true, '']],
            // The browser opens a <details> by itself, the script only moves the focus on
            'fold' => ['f1 keys', true],
            // A table's rows cannot stand in one: a class on the element shows them
            'table' => ['t2 tap', 'is-expanded'],
            // Rows that a computer shows and a phone does not: the first one that waited on this screen
            'between' => ['b3 tap', 'is-expanded'],
            // Opened rows come opened with Back: only these, and only where the list asks for it
            'kept' => [false, 'k1 tap', true, false, false],
            'fewer' => [1, 'Show 2 more', false],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, string, null|string, null|string}>
     */
    public static function provideTaps(): iterable
    {
        yield 'a finger' => [['tap' => 'button'], 'row-3', 'tap', '4 of 6'];
        yield 'the keyboard gets a ring' => [['tap' => 'button', 'keys' => true], 'row-3', 'keys', '4 of 6'];
        yield 'show all, nothing left' => [['tap' => 'all', 'last' => true], 'row-3', 'tap', 'Everything is shown'];
        yield 'how many is not known' => [['tap' => 'button', 'counted' => false], 'row-3', 'tap', 'More is shown'];
        yield 'a tap on the count is no tap' => [['tap' => 'text'], '', null, null];
        yield 'rows that came without a tap (Back, a refresh)' => [[], '', null, null];
    }
}
