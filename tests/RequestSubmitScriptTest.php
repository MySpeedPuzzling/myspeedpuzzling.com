<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What Safari before 16 lacks: form.requestSubmit() (assets/request_submit.js), compared with the browser's own one, and the
 * canvas's roundRect() (assets/result_picture/engine.js) - tests/request-submit-harness.mjs. Every scenario must report "ok".
 */
final class RequestSubmitScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/request-submit-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(9, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    /** Nothing may hear a click or a submit before it does */
    public function testItIsTheFirstImportOfTheSite(): void
    {
        $app = (string) file_get_contents(__DIR__ . '/../assets/app.js');

        self::assertSame(1, preg_match('~^import [^\n]+~m', $app, $first));
        self::assertSame("import './request_submit.js';", $first[0]);
    }
}
