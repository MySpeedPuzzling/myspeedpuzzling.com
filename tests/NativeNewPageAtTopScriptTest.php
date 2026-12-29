<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The iPhone app: a page opened from far down on another one starts at its top, also when the old page's place is heard of
 * only after it came. A scroll that a script or a person made is never undone
 * (assets/native_new_page_at_top.js in jsdom, tests/native-new-page-at-top-harness.mjs).
 *
 * @phpstan-type Steps list<array{0: string, 1?: mixed}>
 * @phpstan-type Facts array{places: list<int>, givenBack: bool, listeners: int, seen: mixed}
 */
final class NativeNewPageAtTopScriptTest extends TestCase
{
    // The page of these tests ends at 560 (1220 - 660), the old one stands at its end, at 1163
    private const int END = 560;

    private const array ARRIVED = [['visit'], ['render']];

    public function testTheOldPlaceHeardTooLateIsUndone(): void
    {
        $longer = ['height' => 5000];

        $scenarios = [
            // What was recorded in the app, event by event
            'the end of the shorter page' => [['visit'], ['late', 1080], ['render', ['height' => 1427]], ['late', 767]],
            'the end of an even shorter one' => [['visit'], ['late', 1080], ['render', ['height' => 1220]], ['late', 560]],
            'the end the page had before it got shorter' => [['visit'], ['render', ['height' => 1427]], ['height', 1153], ['late', 767]],

            'the very place, on a longer page' => [['visit'], ['render', $longer], ['late', 1163]],
            'the place the tab bar pulled it to' => [['visit'], ['late', 1080], ['render', $longer], ['late', 1080]],
            'the same, not told before' => [['visit'], ['render', $longer], ['late', 1080]],
            'the end the page had before it got longer' => [...self::ARRIVED, ['height', 5000], ['late', self::END]],
            'a kept copy first, then the page itself' => [...self::ARRIVED, ['late', self::END], ['render'], ['late', self::END]],
            'two of them' => [...self::ARRIVED, ['late', self::END], ['late', self::END]],
        ];

        foreach ($this->facts($scenarios) as $name => $facts) {
            self::assertSame(0, array_last($facts['places']), $name);
        }
    }

    public function testAScrollSomebodyWantedIsNeverUndone(): void
    {
        $scenarios = ['a third time' => [...self::ARRIVED, ['late', self::END], ['late', self::END], ['late', self::END]]];

        // To the end on purpose, as a result opened at its comments: exactly where the late word would lead
        foreach (['scrollTo', 'scrollBy', 'scrollIntoView', 'scrollTop', 'focus', 'glide'] as $way) {
            $scenarios['a script: ' . $way] = [...self::ARRIVED, ['script', $way], ['late', self::END]];
        }

        foreach (['touchstart', 'wheel', 'keydown'] as $event) {
            $scenarios['a person: ' . $event] = [...self::ARRIVED, ['person', $event], ['late', self::END]];
        }

        foreach ($this->facts($scenarios) as $name => $facts) {
            self::assertSame(self::END, array_last($facts['places']), $name);
            self::assertTrue($facts['givenBack'], $name);
        }
    }

    public function testOnlyTheOldPlaceAndOnlyAtTheBeginning(): void
    {
        $facts = $this->facts([
            'another place' => [...self::ARRIVED, ['late', 300]],
            'later' => [...self::ARRIVED, ['time'], ['late', self::END]],
            'a script that leaves the page where it is' => [...self::ARRIVED, ['script', 'box'], ['script', 'quietFocus'], ['late', self::END]],
            'a page shorter than the screen' => [['visit'], ['render', ['height' => 600]], ['late', 0]],
        ]);

        self::assertSame([1163, 0, 300], $facts['another place']['places']);
        self::assertSame([1163, 0, 0, self::END], $facts['later']['places']);
        self::assertSame([1163, 0, 0, 0, 0], $facts['a script that leaves the page where it is']['places']);
        self::assertSame([1163, 0, 0], $facts['a page shorter than the screen']['places']);

        $top = $this->facts(['from the top' => [...self::ARRIVED, ['late', 5]]], ['stands' => 5]);
        self::assertSame([5, 0, 5], $top['from the top']['places']);

        // The tab bar pulls only a page that stands at its end
        $middle = $this->facts(['from the middle' => [['visit'], ['render', ['height' => 5000]], ['late', 520]]], ['stands' => 600]);
        self::assertSame([600, 0, 520], $middle['from the middle']['places']);
    }

    public function testAPageWithAPlaceOfItsOwnIsLeftAlone(): void
    {
        $arrives = [['render', ['height' => 1823, 'to' => 700]], ['late', 1163]];

        $scenarios = [
            'Back' => [['visit', ['action' => 'restore']], ...$arrives],
            'a refresh in place' => [['visit', ['action' => 'replace', 'preserve' => true]], ...$arrives],
            'an address with a #' => [['visit', ['address' => '/en/faq#pairs']], ...$arrives],
        ];

        foreach ($this->facts($scenarios) as $name => $facts) {
            self::assertSame([1163, 700, 1163], $facts['places'], $name);
            self::assertTrue($facts['givenBack'], $name);
        }

        $steps = [...self::ARRIVED, ['late', self::END]];
        $online = [
            ...$this->facts(['from a page of an online event' => $steps], ['body' => 'links-as-before']),
            ...$this->facts(['to one' => [['visit'], ['render', ['body' => 'links-as-before']], ['late', self::END]]]),
        ];

        foreach ($online as $name => $facts) {
            self::assertSame([1163, 0, self::END], $facts['places'], $name);
        }
    }

    public function testTheBrowsersCallsAreGivenBackInEveryCase(): void
    {
        $scenarios = [
            'the half second is over' => [['time']],
            'a new visit within it' => [['visit']],
            'Back within it' => [['visit', ['action' => 'restore']]],
            'a call that fails' => [['error'], ['time']],
            'the app goes to the background' => [['hidden']],
            'a kept copy first, then the page itself' => [['render'], ['time']],
            'a page of an online event' => [['render', ['body' => 'links-as-before']]],
        ];

        $facts = $this->facts(['until then' => self::ARRIVED, ...array_map(static fn (array $end): array => [...self::ARRIVED, ...$end], $scenarios)]);

        self::assertFalse($facts['until then']['givenBack']);
        unset($facts['until then']);

        foreach ($facts as $name => $case) {
            self::assertTrue($case['givenBack'], $name);
        }
    }

    public function testAWatchedCallIsTheSameCallAndNobodyElsesIsLost(): void
    {
        $facts = $this->facts([
            'call' => [...self::ARRIVED, ['call']],
            'error' => [...self::ARRIVED, ['error'], ['late', self::END]],
            'others, while it is watched' => [['otherBefore'], ...self::ARRIVED, ['otherAfter'], ['asked']],
            'others, afterwards' => [['otherBefore'], ...self::ARRIVED, ['otherAfter'], ['time'], ['asked']],
            'others, and the next page' => [...self::ARRIVED, ['otherAfter'], ['time'], ['late', self::END], ['visit'], ['render'], ['late', self::END]],
        ]);

        self::assertTrue($facts['call']['seen'], 'the same thing, values and answer');
        self::assertSame('thrown on', $facts['error']['seen']);
        self::assertSame([1163, 0, 0, 0], $facts['error']['places']);

        self::assertSame(['before' => 1, 'after' => 1], $facts['others, while it is watched']['seen']);
        self::assertSame(['before' => 1, 'after' => 1], $facts['others, afterwards']['seen']);
        self::assertSame([1163, 0, 0, 0, self::END, self::END, 0, 0], $facts['others, and the next page']['places']);
    }

    public function testNothingStartsOutsideTheIphoneApp(): void
    {
        foreach (['web', 'android'] as $platform) {
            $facts = $this->facts([$platform => [...self::ARRIVED, ['late', self::END]]], ['platform' => $platform])[$platform];

            self::assertSame(0, $facts['listeners'], $platform);
            self::assertTrue($facts['givenBack'], $platform);
            self::assertSame([1163, 0, self::END], $facts['places'], $platform);
        }
    }

    /**
     * @param array<string, Steps> $scenarios
     * @param array<string, mixed> $page
     * @return array<string, Facts>
     */
    private function facts(array $scenarios, array $page = []): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-new-page-at-top-harness.mjs']);
        $process->setInput(json_encode(array_map(static fn (array $steps): array => ['steps' => $steps, ...$page], array_values($scenarios)), JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<Facts> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return array_combine(array_keys($scenarios), $facts);
    }
}
