<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/competitions-management/unfinished-results-plan.md, status "typed time limit" - the real controller of
 * "I didn't finish within the time limit" (assets/controllers/unfinished_result_controller.js, real Stimulus) in jsdom
 * (tests/unfinished-result-harness.mjs): what the add/edit form shows, enables and would post as the hint answers.
 * What the server answers and saves is the controllers' and handlers' tests (SolvingTimeRoundHintControllerTest,
 * PuzzleAddUnfinishedResultTest, UnfinishedTypedTimeLimitTest).
 */
final class UnfinishedResultScriptTest extends TestCase
{
    private const array NOTHING_POSTED = [];

    public function testAnUnknownLimitOffersTheSwitchWhateverTheTimeAndAsksTheLimitOnlyWhileOn(): void
    {
        ['asksLimit' => $asks, 'asksLimitOfRound' => $ofRound] = $this->scenarios(['asksLimit', 'asksLimitOfRound']);

        // Picking the event asks the hint once - the form's event, puzzle, solo and day
        self::assertSame(1, $asks['calls']);
        self::assertSame('/en/solving-time-round-hint?competition=018d0004-0000-0000-0000-000000000001&puzzle=018d0003-0000-0000-0000-000000000005&puzzlers=1&date=01.07.2024', $asks['firstCall']);

        // The switch is offered - with a time typed too (a time within an unknown limit cannot be told) - no "60 min
        // limit" line, no nudge; the limit field is neither shown nor posted while the switch is off
        foreach (['picked' => self::state($asks, 'picked'), 'a time typed' => self::state($asks, 'timeTyped')] as $when => $state) {
            self::assertTrue($state['question'], $when);
            self::assertTrue($state['switchEnabled'], $when);
            self::assertFalse($state['roundLine'], $when);
            self::assertFalse($state['nudge'], $when);
            self::assertFalse($state['limitShown'], $when);
            self::assertFalse($state['limitEnabled'], $when);
            self::assertSame(self::NOTHING_POSTED, $state['posted'], $when);
        }

        // On: pieces and the limit, both posted; the time is the optional total
        self::assertTrue(self::state($asks, 'on')['details']);
        self::assertTrue(self::state($asks, 'on')['limitShown']);
        self::assertTrue(self::state($asks, 'on')['limitEnabled']);
        self::assertSame(['unfinished', 'piecesPlaced', 'timeLimitMinutes'], self::state($asks, 'on')['posted']);
        self::assertSame("The round's time limit - the event has none for this puzzle yet.", self::state($asks, 'on')['limitHelp']);
        self::assertSame('Total time, if you finished it afterwards', self::state($asks, 'on')['timeLabel']);
        // The script writes only the words: the star and "optional" of form/_label.html.twig stand beside them, the class
        // `required` picks one (_result-form.scss)
        self::assertFalse(self::state($asks, 'on')['timeRequired']);
        self::assertSame(2, self::state($asks, 'on')['timeMarks']);

        // Off again: nothing of it posted - a finished save stays as it was
        self::assertFalse(self::state($asks, 'offAgain')['limitEnabled']);
        self::assertSame(self::NOTHING_POSTED, self::state($asks, 'offAgain')['posted']);
        self::assertSame('Time', self::state($asks, 'offAgain')['timeLabel']);
        self::assertTrue(self::state($asks, 'offAgain')['timeRequired']);
        self::assertSame(2, self::state($asks, 'offAgain')['timeMarks']);

        // A round without a limit: the help says the limit becomes the round's for everyone
        self::assertSame('Qualification Round has no time limit on MySpeedPuzzling yet - this sets it for everyone in the round.', $ofRound['limitHelp']);
        self::assertTrue($ofRound['limitEnabled']);
    }

    public function testThePiecesLeftAreSaidWithTheFormOfTheirNumber(): void
    {
        self::assertSame([
            'typed 499' => '· 1 piece left',
            'typed 498' => '· 2 pieces left',
            'typed 495' => '· 5 pieces left',
            'typed 479' => '· 21 pieces left',
            'typed ' => '',
            'typed 500' => '',
            'typed 501' => '',
            'typed x' => '',
        ], $this->scenarios(['piecesLeft'])['piecesLeft']);
    }

    public function testAKnownLimitNeverShowsTheLimitFieldAndKeepsItsRules(): void
    {
        ['knownLimit' => $known] = $this->scenarios(['knownLimit']);

        self::assertTrue(self::state($known, 'picked')['question']);
        self::assertTrue(self::state($known, 'picked')['roundLine']);

        // A time within the limit obviously finished: nothing asked, nothing posted
        self::assertFalse(self::state($known, 'withinLimit')['question']);
        self::assertFalse(self::state($known, 'withinLimit')['switchEnabled']);
        self::assertSame(self::NOTHING_POSTED, self::state($known, 'withinLimit')['posted']);

        // Over it: asked again, with the nudge
        self::assertTrue(self::state($known, 'overLimit')['question']);
        self::assertTrue(self::state($known, 'overLimit')['nudge']);

        // On: the pieces - never the limit field (the round's limit is the limit)
        self::assertTrue(self::state($known, 'on')['details']);
        self::assertFalse(self::state($known, 'on')['limitShown']);
        self::assertFalse(self::state($known, 'on')['limitEnabled']);
        self::assertSame(['unfinished', 'piecesPlaced'], self::state($known, 'on')['posted']);
    }

    public function testAHintThatFailsLeavesTheFormAsWithoutTheController(): void
    {
        ['offline' => $offline, 'renderedThenFailed' => $rendered, 'olderAnswer' => $older] = $this->scenarios(['offline', 'renderedThenFailed', 'olderAnswer']);

        foreach (['offline' => self::state($offline, 'offline'), 'an error page' => self::state($offline, 'errorPage'), 'rendered, then another event failed' => self::state($rendered, 'failed'), "the release before's answer" => $older] as $what => $state) {
            self::assertFalse($state['question'], $what);
            self::assertFalse($state['switchEnabled'], $what);
            self::assertFalse($state['limitEnabled'], $what);
            self::assertSame(self::NOTHING_POSTED, $state['posted'], $what);
            // Nothing is ever blocked - the form is sent as without the controller
            self::assertFalse($state['submitBlocked'], $what);
        }

        // What the page was rendered with is shown until something changes
        self::assertTrue(self::state($rendered, 'rendered')['question']);
        self::assertTrue(self::state($rendered, 'rendered')['switchEnabled']);
    }

    /**
     * @param array<mixed> $facts
     * @return array<mixed>
     */
    private static function state(array $facts, string $key): array
    {
        self::assertArrayHasKey($key, $facts);
        $state = $facts[$key];
        self::assertIsArray($state, $key);

        return $state;
    }

    /**
     * @param list<string> $names
     * @return array<string, array<mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/unfinished-result-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
