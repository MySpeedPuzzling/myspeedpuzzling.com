<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * After a finished upload the import opens (assets/controllers/data_import_upload_controller.js, tests/import-upload-harness.mjs):
 * in the apps in the place of the form, so Back never shows a form that was sent.
 */
final class ImportUploadScriptTest extends TestCase
{
    public function testInTheAppsTheImportTakesThePlaceOfTheForm(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/import-upload-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'web' => ['visits' => [], 'opened' => '#import'],
            'app' => ['visits' => [['#import', ['action' => 'replace']]], 'opened' => ''],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
