<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What a page tells the apps' bar about its name (assets/controllers/native_page_name_controller.js in jsdom,
 * tests/native-page-name-harness.mjs; docs/features/mobile-apps/native-chrome.md "The page's name in the bar").
 */
final class NativePageNameScriptTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $facts = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-page-name-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testOneMessageAtTheStartAndOneAtEachChange(): void
    {
        self::assertSame(self::said('Ravensburger 1000', false), self::$facts['opened']);
        self::assertSame([], self::$facts['halfUnderTheBar'], 'a part of the heading can still be read');
        self::assertSame(self::said('Ravensburger 1000', true), self::$facts['gone']);
        self::assertSame([], self::$facts['further']);
        self::assertSame(self::said('Ravensburger 1000', false), self::$facts['backInSight']);
    }

    public function testBackToAPageFarDownIsRightAtOnce(): void
    {
        self::assertSame(self::said('Ravensburger 1000', true), self::$facts['restoredFarDown'], 'never "in sight" first');
        self::assertSame(self::said('Far below', false), self::$facts['belowTheScreen'], 'not reached yet is not gone');
        self::assertSame(self::said('Far below', true), self::$facts['pastIt'], 'jumped over');
    }

    public function testTheNameFollowsTheHeading(): void
    {
        self::assertSame([], self::$facts['clockTicks']);
        self::assertSame(self::said('Round 2', true), self::$facts['otherWords']);
        self::assertSame(self::said('Round 3', true), self::$facts['replaced']);
        self::assertSame(self::said('Round 3', false), self::$facts['takenAway'], 'no name stays in the bar');
        self::assertSame([], self::$facts['noHeading']);
        self::assertSame(self::said('Came later', false), self::$facts['cameLater']);
        self::assertSame([], self::$facts['hiddenByAScript']);
    }

    public function testAPagesShortNameStandsForItsLongHeading(): void
    {
        self::assertSame(self::said('Insights', false), self::$facts['shortName']);
        self::assertSame(self::said('Insights', true), self::$facts['shortNameGone'], 'the heading decides when');
        self::assertSame([], self::$facts['shortNameStays']);
        self::assertSame([], self::$facts['shortNameNoHeading']);
    }

    public function testTheNameIsWhatCanBeReadInTheHeading(): void
    {
        self::assertSame([
            'onOneLine' => 'A puzzle of cats',
            'linesOfTheirOwn' => 'Flow 500 pieces',
            'lettersMarked' => 'Puzzle',
            'labels' => 'My league',
            'unseen' => 'Jane',
            'longOne' => 299,
            'markup' => 'Tom & <b>Jerry',
            'onlyForReaders' => null,
            'aWindowsOwn' => 'The page',
            'firstSeen' => 'Shown',
        ], self::$facts['names']);
    }

    /**
     * @return list<array{string, string, string, bool, int}>
     */
    private static function said(string $name, bool $gone): array
    {
        return [['page-name', 'state', $name, $gone, 2]];
    }
}
