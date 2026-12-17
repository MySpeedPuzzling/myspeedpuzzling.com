<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The unread mark's seen beacon in the browser (tests/result-comments-unread-harness.mjs, the real Stimulus;
 * docs/features/home-feed/phase-4-comments.md "Unread mark"): a thread with "N new" in view for a second POSTs once with
 * its token, and on the 204 every "N new" of its result on the page goes (the feed card under the modal too) with the
 * entries' names put back; a thread out of view sends nothing; a failed POST keeps the marks; a copy of the thread put
 * back on the page never sends again; a thread re-rendered without the beacon clears its marks by itself.
 */
final class ResultCommentsUnreadScriptTest extends TestCase
{
    public function testTheThreadInViewMarksItselfReadOnce(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/result-comments-unread-harness.mjs']);
        $process->mustRun();

        /** @var array{earlyPosts: int, observed: list<string>, afterSecond: array{posts: list<string>, a: array{marks: list<string>, labels: list<string>, beacon: null|string}, b: list<string>, c: list<string>}, afterReconnect: int, bWithoutBeacon: array{marks: list<string>, labels: list<string>}, arrivals: array{mouse: list<string>, touch: list<string>}} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(0, $result['earlyPosts'], 'Sent before a second in view');
        self::assertSame(['comments-a', 'comments-b', 'comments-c'], $result['observed']);

        $second = $result['afterSecond'];
        self::assertSame(['POST /en/result/a/comments/seen csrf-token', 'POST /en/result/c/comments/seen csrf-token'], $second['posts'], 'Only the threads in view, once each');
        self::assertSame(['', ''], $second['a']['marks'], 'Both "2 new" of the result go - the feed card under the modal too');
        self::assertSame(['Comments, 2', 'Comments, 2'], $second['a']['labels']);
        self::assertSame('', $second['a']['beacon'], 'Sent once: the thread no longer carries its beacon');
        self::assertSame(['1 new'], $second['b'], 'Never in view: still new');
        self::assertSame(['1 new'], $second['c'], 'The POST failed: still new');

        self::assertSame(2, $result['afterReconnect'], 'A copy of the thread shown again sent another beacon');

        self::assertSame([''], $result['bWithoutBeacon']['marks'], 'A thread with nothing new left the stale mark');
        self::assertSame(['Comments, 1'], $result['bWithoutBeacon']['labels']);

        self::assertSame(['TEXTAREA', 'TEXTAREA'], $result['arrivals']['mouse'], 'With a mouse a comment bubble leads into the field');
        self::assertSame(['BODY', 'DIV'], $result['arrivals']['touch'], 'On touch the keyboard covered the thread');
    }
}
