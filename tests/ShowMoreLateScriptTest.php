<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "This takes longer than usual. Try again" under "Show more" after ten seconds (assets/show_more_late.js, docs/design-system/buttons.md):
 * tests/show-more-late-harness.mjs plays a list with a script of its own and a Live component whose server never answers.
 */
final class ShowMoreLateScriptTest extends TestCase
{
    /** @var array<string, array<string, mixed>>|null */
    private static null|array $facts = null;

    /**
     * The waiting question is given up first (the script's own, or the Live component's as a 503), then the same button is pressed
     *
     * @param array<int, int|string> $letGo
     */
    #[DataProvider('provideLists')]
    public function testTryAgainPressesTheSameButtonOnceMore(string $list, string $button, array $letGo): void
    {
        self::assertSame([
            'early' => [],
            'late' => ['words' => ['It takes long.Try again'], 'ring' => true, 'off' => true, 'pressed' => [$button]],
            'again' => ['words' => [], 'ring' => true, 'off' => true, 'pressed' => [$button, $button]],
            'letGo' => $letGo,
            'focus' => $button,
        ], self::facts()[$list]);
    }

    /**
     * @return iterable<string, array{string, string, array<int, int|string>}>
     */
    public static function provideLists(): iterable
    {
        yield 'a list with a script of its own' => ['own script', 'more', ['script']];
        yield '"Show all" stays "Show all"' => ['show all', 'all', ['script']];
        yield 'a Live component' => ['live', 'more', [503]];
    }

    public function testTheWordsGoWithTheRing(): void
    {
        self::assertSame(['words' => [], 'ring' => false, 'off' => false, 'pressed' => ['more']], self::facts()['the answer comes']);
        self::assertSame([], self::facts()['the button is gone']);
    }

    /**
     * The gap among one puzzle's times has no ring in the page (_times.scss)
     */
    #[DataProvider('provideGaps')]
    public function testAGapWhoseRingTheStylesheetDraws(string $gap): void
    {
        self::assertSame([
            'late' => [['gap', 'It takes long.Try again']],
            'again' => ['words' => [], 'pressed' => ['gap', 'gap'], 'focus' => 'gap'],
            'lateAgain' => 1,
            'answered' => [],
            'pressed' => ['gap', 'gap'],
        ], self::facts()[$gap]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGaps(): iterable
    {
        yield 'with an arrow' => ['a gap, its ring on the arrow'];
        yield 'with words only' => ['a gap, its ring on the button'];
    }

    /**
     * One puzzle's times show the ring by an attribute, its class stays (times_board_controller.js)
     */
    public function testARingShownByAnAttributeCountsAsWell(): void
    {
        self::assertSame(['late' => ['It takes long.Try again'], 'again' => [], 'pressed' => ['more', 'more']], self::facts()['a ring shown by an attribute']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function facts(): array
    {
        if (self::$facts === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/show-more-late-harness.mjs']);
            $process->mustRun();

            /** @var array<string, array<string, mixed>> $facts */
            $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$facts = $facts;
        }

        return self::$facts;
    }
}
