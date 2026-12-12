<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The signed-in player's live stream (assets/controllers/mercure_hub_controller.js) sits in <body>, which Turbo replaces
 * on every visit: it closed and reopened its EventSource on each one (production 2026-12-12: about half of the apps'
 * connections lived under 30 s), and a network path that cut the stream right after it opened made the browser
 * reconnect every 3 s for as long as the page was open (855 connections in an hour for one Android player). Runs the
 * controller with a recording EventSource in jsdom (tests/mercure-hub-harness.mjs).
 */
final class MercureHubScriptTest extends TestCase
{
    public function testVisitsWithTheSameTopicsKeepOneStream(): void
    {
        $facts = $this->scenario('sameTopicsKeepTheStream');

        self::assertSame(1, $facts['opened'], 'a visit reopened the stream');
        self::assertSame(1, $facts['live']);
        self::assertSame(1, $facts['streamSources']);
    }

    public function testOtherTopicsOpenTheirOwnStreamAndASignedOutPageClosesItOnceLoaded(): void
    {
        /** @var array{afterOtherTopics: array{opened: int, live: int, url: string}, duringGrace: int, afterGrace: int, streamSources: int} $facts */
        $facts = $this->scenario('otherTopicsAndSignOut');

        self::assertSame(2, $facts['afterOtherTopics']['opened']);
        self::assertSame(1, $facts['afterOtherTopics']['live']);
        self::assertStringContainsString('match=%2Fconversation%2Fc9', $facts['afterOtherTopics']['url']);
        self::assertSame(0, $facts['duringGrace'], 'a message for the player before could still reach the signed-out page');
        self::assertSame(0, $facts['afterGrace']);
        self::assertSame(0, $facts['streamSources']);
    }

    public function testMessagesStillReachTurboAndThePage(): void
    {
        $facts = $this->scenario('messagesAreRouted');

        self::assertSame(1, $facts['streamed']);
        self::assertSame([['type' => 'progress', 'done' => 5]], $facts['json']);
    }

    public function testAStreamCutRightAfterItOpensWaitsInsteadOfReconnectingEveryThreeSeconds(): void
    {
        /** @var array{afterThree: array{closed: bool, waits: list<int>}, waits: list<int>, reopenedOnShow: bool, healthyDropKept: bool} $facts */
        $facts = $this->scenario('quickFailuresBackOff');

        self::assertTrue($facts['afterThree']['closed']);
        self::assertSame([15000], $facts['afterThree']['waits']);
        self::assertSame([30000], $facts['waits']);
        self::assertTrue($facts['reopenedOnShow'], 'shown again, the stream must try at once (bell and chat stay live)');
        self::assertTrue($facts['healthyDropKept']);
    }

    public function testAStreamTheHubRefusedOpensAgainOnTheNextVisit(): void
    {
        $facts = $this->scenario('closedByAnErrorThenAVisit');

        self::assertSame(2, $facts['opened']);
        self::assertSame(1, $facts['live']);
    }

    public function testAClosedStreamOpensAgainWhenThePageIsShown(): void
    {
        $facts = $this->scenario('closedStreamReopensWhenShown');

        self::assertSame(2, $facts['opened']);
        self::assertSame(1, $facts['live']);
    }

    public function testTheNetworkBackEndsABackoffAndStartsTheCountOver(): void
    {
        /** @var array{waiting: array{live: int, waits: int}, reopened: array{opened: int, live: int}, leftToTheBrowser: bool} $facts */
        $facts = $this->scenario('networkBackDuringBackoff');

        self::assertSame(['live' => 0, 'waits' => 1], $facts['waiting']);
        self::assertSame(['opened' => 2, 'live' => 1], $facts['reopened'], 'the stream waited out its backoff with the network back');
        self::assertTrue($facts['leftToTheBrowser']);
    }

    public function testShownAgainEndsABackoff(): void
    {
        $facts = $this->scenario('shownAgainDuringBackoff');

        self::assertSame(2, $facts['opened']);
        self::assertSame(1, $facts['live']);
    }

    public function testAVisitEndsABackoffButKeepsTheCount(): void
    {
        /** @var array{reopened: array{opened: int, live: int}, backToTheBackoff: bool, waits: list<int>} $facts */
        $facts = $this->scenario('visitDuringBackoff');

        self::assertSame(['opened' => 2, 'live' => 1], $facts['reopened'], 'a visit during a backoff did not try');
        self::assertTrue($facts['backToTheBackoff'], 'a path that still cuts the stream: one connection a visit');
        self::assertSame([15000, 30000], $facts['waits']);
    }

    public function testAnOpenStreamIsNeverReopened(): void
    {
        $facts = $this->scenario('openStreamLeftAlone');

        self::assertSame(1, $facts['opened']);
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $name): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/mercure-hub-harness.mjs']);
        $process->setInput(json_encode([$name], JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array<string, mixed>> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $results);
        self::assertArrayNotHasKey('crashed', $results[0], json_encode($results[0], JSON_THROW_ON_ERROR));

        return $results[0];
    }
}
