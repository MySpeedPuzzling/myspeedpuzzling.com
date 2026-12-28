<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * `cover` of the bridge component `overlay`: the page tells an app that darkens its own bars what is on its way over the page,
 * a card from the bottom or a question in the middle (assets/native_cover.js, docs/features/mobile-apps/native-chrome.md "The
 * bars and an open window"). Said when a window starts to move, never when it has arrived; every page starts with "nothing
 * open", or the bars would stay away. An app without the name `bars`, or with the switch off (NativeCoveredBarsTest), hears exactly what it always heard.
 *
 * Runs the real controller, Stimulus, Bootstrap and list behind ⋯ in jsdom (tests/native-overlay-cover-harness.mjs).
 */
final class NativeOverlayCoverTest extends TestCase
{
    private const array NOTHING_OPEN = ['open' => false, 'window' => false, 'cover' => null];

    /** @var array<string, array<string, mixed>>|null one process for the whole class */
    private static null|array $facts = null;

    private const array SCENARIOS = [
        'window', 'sheet', 'switched', 'installed', 'kinds', 'questionOverCard', 'refused', 'filters', 'list', 'playerCard', 'ownWindows', 'dialog', 'onlineEvent',
        'turned', 'nextPage', 'refreshed', 'broughtBack', 'copies',
    ];

    public function testItIsSaidWhenAWindowStartsToMoveBothWays(): void
    {
        foreach (['window', 'filters'] as $kind) {
            $facts = self::facts($kind);

            // Only the dim is on its way: the window itself is there with the second message
            self::assertSame(['show', ['open' => false, 'window' => true, 'cover' => 'card'], ['open' => true, 'window' => true, 'cover' => 'card'], 'shown'], $facts['opening'], $kind);
            // `open` keeps its moment: Back is free once the window is gone
            self::assertSame(['hide', ['open' => true, 'window' => true, 'cover' => null], self::NOTHING_OPEN, 'hidden'], $facts['closing'], $kind);
        }

        self::assertSame(['messages' => [['open' => true, 'window' => true, 'cover' => 'card'], self::NOTHING_OPEN]], self::facts('playerCard'));
        self::assertSame([
            'opened' => [['open' => true, 'window' => false, 'cover' => 'card']],
            'leaving' => [self::NOTHING_OPEN],
        ], self::facts('list'));
    }

    public function testASheetSaysNoOtherWordFirst(): void
    {
        self::assertSame(['opening' => ['card', 'card'], 'closing' => [null, null]], self::facts('sheet'));
    }

    public function testTheMarkOnHtmlFollowsEveryPage(): void
    {
        self::assertSame(['on' => true, 'off' => false, 'onAgain' => true], self::facts('switched'));
    }

    public function testAnInstalledAppHearsWhatItAlwaysHeard(): void
    {
        self::assertSame([
            'first' => [['open' => false, 'window' => false]],
            'opening' => ['show', ['open' => false, 'window' => true], ['open' => true, 'window' => true], 'shown'],
            'closing' => ['hide', ['open' => false, 'window' => false], 'hidden'],
        ], self::facts('installed'));
        self::assertSame(['opened' => [], 'open' => true, 'last' => null], self::facts('ownWindows')['installed']);
    }

    public function testACardComesFromTheBottomAndAQuestionStandsInTheMiddle(): void
    {
        self::assertSame([
            'window' => ['card', 'card'],
            'fullScreen' => ['card', 'card'],
            'question' => ['question', 'question'],
            'tablet' => ['question', 'question'],
        ], self::facts('kinds'));
        self::assertSame(['card' => ['card', null], 'question' => ['question', null], 'photo' => [null, null]], self::facts('dialog'));
        self::assertSame(['onItsSide' => ['question'], 'again' => 1], self::facts('turned'));
    }

    public function testTheBarStaysAwayUnderAQuestionOverACard(): void
    {
        $facts = self::facts('questionOverCard');

        // However often it is said: always the same
        self::assertIsArray($facts['over']);
        foreach ($facts['over'] as $cover) {
            self::assertSame('card', $cover);
        }
        self::assertIsArray($facts['after']);
        self::assertNotSame([], $facts['after']);
        foreach ($facts['after'] as $cover) {
            self::assertNull($cover);
        }
    }

    public function testAWindowThatIsRefusedSaysNothing(): void
    {
        self::assertSame(['opening' => [], 'closing' => []], self::facts('refused'));
    }

    public function testBackClosesTheWindowsWithAScriptOfTheirOwn(): void
    {
        self::assertSame([
            'opened' => [['open' => true, 'window' => false, 'cover' => 'card']],
            'open' => false,
            'last' => self::NOTHING_OPEN,
        ], self::facts('ownWindows')['app']);
    }

    public function testThePagesOfOnlineEventsLeaveTheBarsAlone(): void
    {
        self::assertSame(['covers' => [null]], self::facts('onlineEvent'));
    }

    public function testEveryPageStartsWithNothingOpen(): void
    {
        self::assertSame([self::NOTHING_OPEN], self::facts('window')['first']);
        self::assertSame(['next' => [self::NOTHING_OPEN], 'later' => []], self::facts('nextPage'), 'a link in an open window');
        self::assertSame(['covers' => [null]], self::facts('refreshed'), 'a refreshed page without its window');
        self::assertSame(['messages' => [self::NOTHING_OPEN]], self::facts('broughtBack'), 'a page the browser brings back whole');
        self::assertSame(['plain' => true, 'scanner' => false, 'organisers' => false], self::facts('copies'), 'a copy for Back is never kept with a window open');
    }

    /**
     * @return array<string, mixed>
     */
    private static function facts(string $scenario): array
    {
        if (self::$facts === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/native-overlay-cover-harness.mjs']);
            $process->setInput(json_encode(self::SCENARIOS, JSON_THROW_ON_ERROR));
            $process->setTimeout(60);
            $process->mustRun();

            /** @var list<array<string, mixed>> $facts */
            $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$facts = array_combine(self::SCENARIOS, $facts);
        }

        return self::$facts[$scenario];
    }
}
