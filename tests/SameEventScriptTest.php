<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The real controller of "Is it one of these?" under the day of a new event (assets/controllers/same_event_controller.js, real
 * Stimulus) in jsdom (tests/same-event-harness.mjs): one question once everything is there, the newest one counts, a failure
 * shows nothing and the form never waits. What the server answers is EventWizardSameEventTest.
 */
final class SameEventScriptTest extends TestCase
{
    public function testItAsksOnceEverythingIsThereAndNeverWhileTyping(): void
    {
        $complete = $this->scenario('complete');

        self::assertSame(0, $complete['before'], 'Nothing while something is missing or a field is still being typed in.');
        self::assertSame(1, $complete['calls'], 'The calendar tells the day twice.');
        self::assertSame('/en/new-event/same?name=Hedgehog+Open&day=15.05.2027&country=7&online=0&location=&draft=d1', $complete['url']);
        self::assertSame('found', $complete['shown']);
        self::assertSame(0, $complete['submits']);

        $online = $this->scenario('online');
        self::assertSame(0, $online['before']);
        self::assertSame('/en/new-event/same?name=Hedgehog+Open&day=15.05.2027&country=&online=1&location=&draft=d1', $online['url']);
    }

    public function testOnlyTheNewestQuestionCounts(): void
    {
        self::assertSame(['other' => 1, 'calls' => 2, 'olderAborted' => true, 'shown' => 'second'], $this->scenario('newer'));
        self::assertSame(['nothing' => '', 'again' => 'found', 'noName' => '', 'calls' => 3], $this->scenario('gone'));
    }

    public function testAFailureShowsNothingAndTheFormNeverWaits(): void
    {
        $nothing = ['shown' => '', 'calls' => 2];

        self::assertSame(['offline' => $nothing, 'error' => $nothing, 'signedOut' => $nothing], $this->scenario('failures'));
        self::assertSame(['submits' => 1, 'calls' => 1], $this->scenario('waiting'));
    }

    /**
     * @return array<mixed>
     */
    private function scenario(string $name): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/same-event-harness.mjs']);
        $process->setInput(json_encode([$name], JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $crashed = $answers[0]['crashed'] ?? null;
        self::assertNull($crashed, is_string($crashed) ? $crashed : '');

        return $answers[0];
    }
}
