<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The scanner's "Puzzle not found" sheet scrolls inside: a refused "Add puzzle" brings its error line into sight, a missing
 * photo its field, and a field that is left leaves the page behind where it was. On a phone a sheet or a question takes the cursor
 * out of the typed code's field, its keyboard stood over it; a code that is found keeps it, its row in sight above (assets/controllers/multiscan_controller.js) -
 * tests/multiscan-refusal-harness.mjs. Every scenario must report "ok".
 */
final class MultiscanRefusalScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/multiscan-refusal-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(26, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    /** `autofocus` scrolls the words above the search away - the script gives the cursor, where there is a mouse */
    public function testTheSearchDoesNotTakeTheCursorByItself(): void
    {
        $tray = (string) file_get_contents(__DIR__ . '/../templates/components/MultiscanTray.html.twig');

        self::assertStringContainsString('id="multiscan-resolve-query"', $tray);
        self::assertStringNotContainsString('autofocus', $tray);
    }

    /** The press on the button must not take the cursor before the answer is there */
    public function testTheButtonBesideTheTypedCodeKeepsTheCursor(): void
    {
        self::assertStringContainsString(
            'data-action="mousedown->multiscan#keepTyping click->multiscan#submitTyped"',
            (string) file_get_contents(__DIR__ . '/../templates/multiscan/_scanner.html.twig'),
        );
    }

    /** What the script looks for is what the template writes */
    public function testTheErrorLineOfTheSheetCarriesItsMark(): void
    {
        self::assertMatchesRegularExpression(
            '/multiscan-sheet-body" data-multiscan-resolve>.*\{% if this\.resolveError %\}\s*<div [^>]*data-multiscan-refusal>/s',
            (string) file_get_contents(__DIR__ . '/../templates/components/MultiscanTray.html.twig'),
        );
    }
}
