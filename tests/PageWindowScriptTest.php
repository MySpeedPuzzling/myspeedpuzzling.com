<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The page's window while its content is on the way (tests/page-window-harness.mjs, DESIGN.md "The Loading Rule"): what was
 * tapped stays pressed until the window is there or the request failed, a slow answer gets grey shapes, "Try again" asks for
 * the same address and a window closed meanwhile stays closed. A window with a history entry of its own (Back closes it)
 * takes it along when it goes, whatever a link tapped while it closed answers.
 */
final class PageWindowScriptTest extends TestCase
{
    public function testTheTapIsAnsweredAtOnceAndASlowWindowShowsShapes(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/page-window-harness.mjs']);
        $process->mustRun();

        $result = ['window' => 'Result', 'pressed' => [], 'ownEntry' => true, 'turboListens' => false];
        $gone = ['window' => null, 'pressed' => [], 'ownEntry' => false, 'turboListens' => true];
        $failed = ['window' => 'failed'] + $gone;
        $leaving = ['window' => null, 'pressed' => ['link'], 'ownEntry' => true, 'turboListens' => false];
        $open = static fn (string $what): array => ['window' => $what, 'pressed' => [], 'busy' => []];

        self::assertSame([
            'tapped' => ['window' => null, 'pressed' => ['link'], 'busy' => ['link']],
            'quickAnswer' => $open('Content'),
            // A row that opens as a whole shows it as a whole, a closed menu by its button
            'rowTapped' => ['window' => null, 'pressed' => ['row'], 'busy' => ['row-link']],
            'slow' => $open('shapes'),
            'askedAgain' => $open('shapes') + ['asks' => 'https://example.test/card'],
            'slowAnswer' => $open('Content'),
            'menuTapped' => ['window' => null, 'pressed' => ['menu'], 'busy' => ['item']],
            'failed' => $open('failed'),
            'closedWhileWaiting' => ['window' => null, 'pressed' => [], 'busy' => []],
            // A one-tap action answers with a stream: no window, no shapes later, and Back is the page's again
            'closingThenStream' => ['open' => $result, 'after' => $gone, 'later' => $gone],
            'closingThenSlowStream' => ['open' => $result, 'after' => $gone, 'later' => $gone],
            'closingThenFailed' => ['open' => $result, 'after' => $failed, 'later' => $failed],
            'closingThenFailedClosed' => $gone,
            'closingThenWindow' => ['open' => $result, 'after' => $result, 'later' => $result],
            'back' => $gone,
            // Whenever the failure comes, it is said, and the closed window leaves no entry behind
            'failedWhileClosing' => ['before' => $leaving, 'after' => $failed, 'closed' => $gone],
            'failedBeforePopstate' => ['before' => $leaving, 'after' => $failed, 'closed' => $gone],
            'failedAfterPopstate' => ['before' => ['window' => null, 'pressed' => ['link']] + $gone, 'after' => $failed, 'closed' => $gone],
            // Closed while it still opened: the next link is answered like any other
            'whileOpeningSlow' => ['tapped' => ['row'], 'after' => ['window' => 'shapes'] + $gone, 'closed' => $gone],
            'whileOpeningShapesDue' => ['tapped' => ['row'], 'after' => ['window' => 'shapes'] + $gone, 'closed' => $gone],
            'whileOpeningAnswer' => ['tapped' => ['row'], 'after' => $result, 'closed' => $gone],
            'whileOpeningLateAnswer' => ['tapped' => ['row'], 'after' => $result, 'closed' => $gone],
            'whileOpeningStream' => ['tapped' => ['row'], 'after' => $gone, 'closed' => $gone],
            'whileOpeningFailed' => ['tapped' => ['row'], 'after' => $failed, 'closed' => $gone],
            'whileOpeningFailedLater' => ['tapped' => ['row'], 'after' => $failed, 'closed' => $gone],
            // Its content came after the shapes: Back closes it all the same
            'slowResult' => $result,
            'slowResultBack' => $gone,
            // One frame: the shapes go as the content comes, and the window has its size
            'contentIsIn' => $open('Large') + ['large' => true],
            'contentLoaded' => $open('Large') + ['large' => true],
            'shapesAgain' => $open('shapes'),
            'shapesTooLate' => ['window' => null, 'pressed' => ['link'], 'busy' => ['link']],
            'shapesTooLateLoaded' => $open('Large'),
            'closedBeforeLoaded' => ['window' => null, 'pressed' => [], 'busy' => []],
            'innerFrame' => 'its own',
            // [the shapes, the failure, the content, closed]: a sheet from the start, or an ordinary window all the way
            'sheetResult' => ['look', 'look', 'look', null],
            'sheetForm' => [null, null, null, null],
            // The pages of online events load as before until March 2027
            'sheetOnlineEvent' => [null, null, 'look', null],
            'onlineEventIsIn' => $open('shapes') + ['large' => false],
            'onlineEventLoaded' => $open('Large') + ['large' => true],
            'onlineEventShapesLate' => $open('shapes'),
            'onlineEventShapesLateLoaded' => $open('Large'),
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
