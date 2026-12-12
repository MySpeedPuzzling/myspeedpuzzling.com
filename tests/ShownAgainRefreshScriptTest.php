<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A page shown again in the apps hears `msp:shown-again` and, on a class B page once the morph is in,
 * `msp:page-refreshed` within a second - each asked the server again: on production 2026-12-12 about half of the apps'
 * applause count requests and 40 % of the comment count requests repeated the same URL within 1.5 s (docs/features/mobile-apps/performance.md).
 * Runs the comments counts' hook and assets/refresh_coalesce.js in jsdom (tests/shown-again-refresh-harness.mjs).
 */
final class ShownAgainRefreshScriptTest extends TestCase
{
    public function testShownAgainAndTheMorphAskOnceAndAnotherPageAFailureOrALaterShowAsksAgain(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/shown-again-refresh-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array{afterShownAgain: array{comments: int, reactions: int}, count: string, afterBackToTheFirstPage: array{comments: int, reactions: int}, afterFailures: array{comments: int, reactions: int}, insideWindow: int, afterWindow: int} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['comments' => 1, 'reactions' => 1], $result['afterShownAgain'], 'shown again + refreshed asked twice');
        self::assertSame('4', $result['count'], 'the fresh count is written');
        // Home's feed is a held block the morph never touches: only these asks refresh its counts
        self::assertSame(['comments' => 2, 'reactions' => 2], $result['afterBackToTheFirstPage'], 'Back to the first page inside the window kept stale counts');
        // offline (asked), 503 (asked again), ok (asked), then the pair's second signal dropped
        self::assertSame(['comments' => 5, 'reactions' => 5], $result['afterFailures'], 'a failed ask held the next signal back');
        self::assertSame(1, $result['insideWindow']);
        self::assertSame(2, $result['afterWindow'], 'a show after the window must ask again');
    }
}
