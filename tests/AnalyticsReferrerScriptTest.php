<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Google Analytics hears which site a visitor came from, never the address of a page of ours: it may carry a token
 * (.claude/rules/frontend.md "Private addresses"). tests/analytics-referrer-harness.mjs runs the real controller under node.
 */
final class AnalyticsReferrerScriptTest extends TestCase
{
    public function testAPageOfOursIsNeverReportedWithItsAddress(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/analytics-referrer-harness.mjs']);
        $process->mustRun();

        $config = static fn (string $referrer): array => ['config', 'G-TESTING', ['page_referrer' => $referrer]];

        self::assertSame([
            'https://example.test/en/claim/S3cretT0ken' => $config('https://example.test/'),
            'https://example.test/login?return=/en/compete/S3cretT0ken' => $config('https://example.test/'),
            'https://example.test.other.test/page' => $config('https://example.test.other.test/page'),
            'https://search.test/' => $config('https://search.test/'),
            '' => $config(''),
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
