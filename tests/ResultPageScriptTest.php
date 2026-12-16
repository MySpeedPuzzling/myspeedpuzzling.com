<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Nothing on the result page may hurt it (docs/features/result-page.md "Rules"): a picture that fails or comes late and a
 * frame that cannot load go away quietly, the time stays (tests/result-page-harness.mjs runs the real scripts).
 */
final class ResultPageScriptTest extends TestCase
{
    public function testFailingPicturesAndFramesGoAwayAndTheTimeStays(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/result-page-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $result['failures']);
        self::assertSame(5, $result['timesShown']);

        // The piece and its hole: over a picture that is there, once per result
        self::assertSame(['good' => 2, 'again' => 0, 'broken' => 0, 'undecodable' => 0, 'late' => 0], $result['landing']);
        self::assertSame(['good' => 0, 'again' => 0, 'broken' => 0, 'undecodable' => 0, 'late' => 0], $result['afterwards'], 'nothing stays over the picture');
        self::assertTrue($result['brokenPictureHidden']);

        self::assertSame(['missing' => true, 'offline' => true, 'fine' => false], $result['hidden']);
        self::assertSame(['missing' => true, 'offline' => true], $result['prevented'], 'no "Content missing" from Turbo');
    }
}
