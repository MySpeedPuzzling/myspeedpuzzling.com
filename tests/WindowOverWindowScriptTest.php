<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A window that opens over the shared window: "Please verify your time" or the photo editor over "Edit time". Closing it
 * closed the window under it too, and everything typed there was lost: Bootstrap's `hidden.bs.modal` and Escape travel up to
 * the shared window, which took them for its own (dynamic_modal_controller.js).
 *
 * @phpstan-type Facts array{shared: bool, typed: null|string, layout: string, upper: int, greys: int, pageHeld: bool, focusInside: bool, scrolled: int}
 */
final class WindowOverWindowScriptTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function upperWindows(): iterable
    {
        yield 'inside the shared window' => ['question'];
        yield 'at the end of the page' => ['editor'];
    }

    #[DataProvider('upperWindows')]
    public function testClosingTheUpperWindowKeepsTheOneUnderIt(string $upper): void
    {
        [$answered, $escape, $outside] = $this->scenarios([['answered', $upper], ['escape', $upper], ['outside', $upper]]);

        self::assertSame(1, $answered['before']['upper'], 'the scenario must have a window over the window');

        foreach (['answered' => $answered, 'Escape' => $escape, 'a tap outside' => $outside] as $way => $facts) {
            self::assertTrue($facts['after']['shared'], $way);
            self::assertSame('2', $facts['after']['typed'], $way);
            self::assertStringContainsString('modal-dialog-scrollable', $facts['after']['layout'], $way);
            self::assertSame(0, $facts['after']['upper'], $way);
            self::assertSame(1, $facts['after']['greys'], $way);
            self::assertTrue($facts['after']['pageHeld'], $way . ': the page behind would scroll');
            self::assertTrue($facts['after']['focusInside'], $way);
        }

        foreach ([$answered, $escape] as $facts) {
            $this->assertAllClosed($facts['closed']);
        }
    }

    public function testAnAnswerThatComesWhileTheUpperWindowStillClosesIsShown(): void
    {
        [$saved, $refused] = $this->scenarios([['savedWhileClosing', 'question'], ['refusedWhileClosing', 'question']]);

        $this->assertAllClosed($saved['closed']);
        self::assertTrue($refused['after']['shared']);
        self::assertSame('2', $refused['after']['typed']);
        self::assertSame(1, $refused['after']['greys']);
        self::assertTrue($refused['after']['pageHeld'], 'the page behind would scroll');
        $this->assertAllClosed($refused['closed']);
    }

    /**
     * A phone on its side (_window.scss `$window-low-screen`)
     */
    public function testNewContentStartsAtTheTopAndARefusedFormStaysAtItsButtons(): void
    {
        [$new, $refused] = $this->scenarios([['contentAtTheEnd', 'form-end'], ['contentAtTheEnd', 'form-end-wrong']]);

        self::assertSame(0, $new['after']['scrolled']);
        self::assertSame(200, $refused['after']['scrolled'], '"One thing is missing. Go there" stands at the buttons');
    }

    /**
     * @param Facts $facts
     */
    private function assertAllClosed(array $facts): void
    {
        self::assertFalse($facts['shared']);
        self::assertNull($facts['typed']);
        self::assertSame(0, $facts['upper']);
        self::assertSame(0, $facts['greys'], 'the page stays grey');
        self::assertFalse($facts['pageHeld'], 'the page cannot be scrolled');
    }

    /**
     * @param list<array{string, string}> $scenarios
     * @return list<array<string, Facts>>
     */
    private function scenarios(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/window-over-window-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, Facts>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
