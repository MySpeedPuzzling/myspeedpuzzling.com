<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What the puzzle page's small bar tells of its height (compact_bar_controller.js): <html> for the anchors, the page's own part
 * for the names of the columns that stick under it (_times.scss). jsdom has no layout - the places are looked at in a browser.
 */
final class CompactBarScriptTest extends TestCase
{
    public function testItsHeightIsTheAnchorsAndThePagesOwnAndAKeptPageBringsItAlong(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/compact-bar-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        self::assertSame([
            'hidden' => ['html' => '57px', 'page' => '57px', 'shown' => false],
            'shown' => ['html' => '57px', 'page' => '57px', 'shown' => true],
            // A write restyles everything below it: none when the bar comes, none for the same height
            'sameHeight' => 0,
            'twoLines' => ['html' => '76px', 'page' => '76px', 'shown' => true],
            // Turbo keeps <html>: the next page may have no bar
            'left' => ['html' => '', 'page' => null, 'shown' => null],
            // Before any script: the bar is there, and so is the place of what sticks under it
            'back' => ['html' => '', 'page' => '76px', 'shown' => true],
            'backAgain' => ['html' => '76px', 'page' => '76px', 'shown' => true],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * The names of the columns know from the bar itself whether it is there, and move as long as it does
     */
    public function testTheNamesOfTheColumnsMoveTogetherWithTheBar(): void
    {
        $times = (string) file_get_contents(__DIR__ . '/../assets/styles/_times.scss');
        $bar = (string) file_get_contents(__DIR__ . '/../assets/styles/_compact-bar.scss');

        self::assertStringContainsString('.compact-bar.is-visible ~ .puzzle-main .times-table > thead', $times);
        self::assertSame(1, preg_match('~\.compact-bar \~ \.puzzle-main \.times-table > thead \{[^}]*transition: top (?<slide>[^;]+);~', $times, $head));
        self::assertStringContainsString("transition: transform {$head['slide']},", $bar);

        // Brothers in the page, the bar first
        $page = (string) file_get_contents(__DIR__ . '/../templates/puzzle_detail.html.twig');
        self::assertMatchesRegularExpression('~\n {8}<div class="compact-bar" .*\n {8}<div class="puzzle-main">~s', $page);
    }
}
