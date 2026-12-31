<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\PHPStan;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class SystemClockRuleTest extends TestCase
{
    /**
     * In a process of its own, without opcache: inside a test worker PHPStan (2.4) invalidates every file the worker has
     * loaded, and a CLI process never gets that memory back - about 350 of a worker's 512 MB of opcache were lost
     * (2026-12-31, docs/ci-pipeline.md "Worker memory").
     */
    public function testReportsEveryReadOfTheSystemClockAndNothingElse(): void
    {
        $process = new Process([
            PHP_BINARY,
            '-d',
            'opcache.enable_cli=0',
            'vendor/bin/phpunit',
            '--no-configuration',
            '--bootstrap=vendor/autoload.php',
            '--do-not-record-test-run-history',
            '--colors=never',
            // Exit code 0 only when the analysis really ran
            '--fail-on-empty-test-suite',
            '--fail-on-skipped',
            __DIR__ . '/SystemClockRuleAnalysis.php',
        ], dirname(__DIR__, 2), timeout: 120);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    public function testAMomentIsRelativeWhenItIsCountedFromNow(): void
    {
        foreach (['now', 'today', 'tomorrow', 'yesterday', 'midnight', 'noon', '+1 day', '-3 days', 'next monday', 'last friday', 'first day of this month', 'last day of next month', '12:00', 'today 08:00', 'october 14', '', ' '] as $moment) {
            self::assertTrue(SystemClockRule::isRelative($moment), $moment);
        }

        foreach (['2026-10-14 12:00:00', '2026-10-14', '2026-10-14T12:00:00+02:00', '@1700000000', 'first monday of october 2026', '14 October 2026 08:00', 'not a date at all'] as $moment) {
            self::assertFalse(SystemClockRule::isRelative($moment), $moment);
        }
    }
}
