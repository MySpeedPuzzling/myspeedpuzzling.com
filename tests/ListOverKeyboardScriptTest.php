<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * On a phone the list under a field goes down to the keyboard and ends inside a row (assets/list_end.js, assets/list_over_keyboard.js,
 * docs/design-system/forms.md "The list under a field") - tests/list-over-keyboard-harness.mjs. Every scenario must report "ok".
 */
final class ListOverKeyboardScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/list-over-keyboard-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(21, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    /** A swipe on a list that scrolls, at its top or its end, leaves the page behind it where it is: with a finger only, never on an online event's page */
    public function testAListAtItsEndKeepsThePageBehindIt(): void
    {
        $styles = file_get_contents(__DIR__ . '/../assets/styles/_tom-select.scss');

        self::assertIsString($styles);
        self::assertMatchesRegularExpression(
            '/@media \(pointer: coarse\) \{\s*(?:\/\/[^\n]*\s*)?\.lists-to-keyboard \.ts-dropdown-content \{\s*overscroll-behavior: contain;/',
            $styles,
        );
    }

    /** The cursor's step from a chosen brand to its puzzles is the only one that keeps the browser from moving the page */
    public function testOnlyTheStepFromBrandToPuzzleUsesTheFocusWithoutScrolling(): void
    {
        $controller = file_get_contents(__DIR__ . '/../assets/controllers/time_form_autocomplete_controller.js');

        self::assertIsString($controller);
        self::assertSame(1, preg_match('/^    _moveOnToPuzzle\(\) \{.*?^    \}/ms', $controller, $step));
        self::assertSame(2, substr_count($step[0], 'focusNextField('));
        self::assertSame(2, substr_count($controller, 'focusNextField('));
    }
}
