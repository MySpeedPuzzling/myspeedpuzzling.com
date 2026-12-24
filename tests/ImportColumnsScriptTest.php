<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A year typed beside "Another year" on a sheet's page picks that answer, of its own question only - the real
 * controller (assets/controllers/data_import_columns_controller.js) in jsdom (tests/import-columns-harness.mjs). What
 * the server does without the script: UndatedSolvesScreenTest.
 */
final class ImportColumnsScriptTest extends TestCase
{
    public function testATypedYearPicksAnotherYear(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/import-columns-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'emptied' => [],
            'typed' => ['answer-2-other'],
            'another' => ['answer-2-1'],
            'again' => ['answer-2-other'],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
