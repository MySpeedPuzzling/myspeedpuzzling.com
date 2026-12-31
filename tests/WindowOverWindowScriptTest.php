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
     * "Show earlier comments" (assets/frame_more.js) or a part that says "This did not load" (loading_place_controller.js): what is
     * typed in the window stays
     */
    public function testAPartThatDealsWithItsOwnFailureLeavesTheWindowOpen(): void
    {
        [$dealtWith, $stillLoading] = $this->failures('dealt with inside', 'still loading');

        foreach ([$dealtWith, $stillLoading] as $answer) {
            self::assertTrue($answer['after']['shared']);
            self::assertSame('2', $answer['after']['typed']);
            self::assertSame([0, false], [$answer['visits'], $answer['isBusy']]);
        }

        self::assertSame('This did not load.', $stillLoading['says']);
    }

    /**
     * Never in silence: the window goes and the error page is there to be seen
     */
    public function testAnErrorPageNobodyDealsWithIsShownAsAPage(): void
    {
        foreach ($this->failures('by nobody', 'its form', 'form of the window') as $answer) {
            self::assertSame([false, 1], [$answer['after']['shared'], $answer['visits']]);
        }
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
     * Two scripts look after a refused form in a window: refused_form.js shows the topmost mistake, the window itself goes to a
     * sentence about the whole form. They must not pull it to and fro
     */
    public function testARefusedFormInAWindowStaysAtItsTopmostMistake(): void
    {
        $kinds = ['fieldUnderWhatAlwaysStood', 'fieldAboveTheSentence', 'sentenceAboveTheField', 'sentenceFirstOfAll', 'fieldWithoutALineAtTheEnd', 'sentenceAlone', 'onlyWhatAlwaysStood'];
        /** @var list<list<array{shownAt: int, scrolled: int, focus: string}>> $answers */
        $answers = $this->answersOf(array_map(static fn (string $kind): array => ['refused', $kind], $kinds));
        $answers = array_combine($kinds, $answers);

        $field = ['shownAt' => 300, 'scrolled' => 300, 'focus' => 'wrong'];
        self::assertSame([$field, $field], $answers['fieldUnderWhatAlwaysStood'], 'a sentence that stood there before is no reason, the second time neither');
        self::assertSame([$field], $answers['fieldAboveTheSentence']);
        self::assertSame([['shownAt' => 300, 'scrolled' => 300, 'focus' => 'about']], $answers['sentenceAboveTheField']);
        self::assertSame([['shownAt' => 0, 'scrolled' => 0, 'focus' => 'about']], $answers['sentenceFirstOfAll'], 'nothing above it but the name of the window and its ×: both stay in sight');
        self::assertSame([$field], $answers['fieldWithoutALineAtTheEnd']);

        foreach ($answers['sentenceAlone'] as $time => $answer) {
            self::assertSame([0, 'about'], [$answer['scrolled'], $answer['focus']], 'refused as a whole, time ' . $time + 1);
        }

        self::assertCount(2, $answers['sentenceAlone']);
        self::assertSame([0, 'dynamic-modal-container'], [$answers['onlyWhatAlwaysStood'][0]['scrolled'], $answers['onlyWhatAlwaysStood'][0]['focus']]);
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
        /** @var list<array<string, Facts>> $facts */
        $facts = $this->answersOf($scenarios);

        return $facts;
    }

    /**
     * @return list<array{after: Facts, visits: int, isBusy: bool, says: null|string}>
     */
    private function failures(string ...$kinds): array
    {
        /** @var list<array{after: Facts, visits: int, isBusy: bool, says: null|string}> $answers */
        $answers = $this->answersOf(array_map(static fn (string $kind): array => ['partFails', $kind], array_values($kinds)));

        return $answers;
    }

    /**
     * @param list<array{string, string}> $scenarios
     */
    private function answersOf(array $scenarios): mixed
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/window-over-window-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
