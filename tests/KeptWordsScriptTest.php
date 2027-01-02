<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Comments and chat messages keep their words on the device until they are sent (assets/kept_words.js, real Stimulus in
 * jsdom: tests/kept-words-harness.mjs): back after Back or a reload, never twice, never for another account.
 */
final class KeptWordsScriptTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $facts = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/kept-words-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testTheWordsAreBackAndTheFieldKnowsIt(): void
    {
        self::assertSame(['words' => 'Lovely puzzle, was the sky', 'parent' => '', 'chip' => '', 'send' => true], self::$facts['back']);
        self::assertSame(['words' => '', 'parent' => '', 'chip' => '', 'send' => false], self::$facts['emptied'], 'Emptied by hand stays empty');
        self::assertSame('', self::$facts['otherChat'], 'Each conversation has its own words');
        self::assertSame('For the first', self::$facts['sameChat']);
        self::assertSame('What the server sent back', self::$facts['serverWins']);
    }

    /**
     * A time starts at 0 and a day at today: that is nothing typed, and what was typed comes back over it
     */
    public function testAFieldThatNeverStartsEmptyAndATickBox(): void
    {
        self::assertSame(['1', '0', '31.12.2026', true], self::$facts['solve']);
        self::assertSame(0, self::$facts['solveAsFresh'], 'Set back by hand is nothing to keep');
        self::assertSame(['0', '0', '02.01.2027', false], self::$facts['solveUntouched']);
        self::assertSame(['3', '0', '02.01.2027', false], self::$facts['solveServerWins']);
        self::assertSame(['4', '0', '30.12.2026', false], self::$facts['solveRefusedAndLeft']);
        self::assertSame(['fields' => ['0', '0', '02.01.2027', false], 'left' => 0], self::$facts['solveSaved']);
        self::assertSame(['1', '0', '02.01.2027', false], self::$facts['solveAfterMidnight'], 'The day the time was typed on');
        self::assertSame(['0', '0', '03.01.2027', false], self::$facts['solveNothingTypedAfterMidnight'], 'Nothing typed: the new today');
        self::assertSame(['31.12.2026', '31.12.2026'], self::$facts['solveCalendarFirst'], 'The field people see has the day too');
    }

    public function testEachFieldOfAFormKeepsItsOwnAndOnlyTheSentFormForgets(): void
    {
        self::assertSame(['Dark puzzles', '', ''], self::$facts['onlyTheTitle']);
        self::assertSame(['Dark puzzles', 'I sort at night', ''], self::$facts['anotherThing'], 'A report of one thing never shows up at another');
        self::assertSame(['', '', 'Rude words'], self::$facts['oneFormSent']);
    }

    /**
     * A report holds words about somebody else: cleared exactly as a comment is
     */
    public function testAReportIsGoneWithTheSignOutAndForAnotherAccount(): void
    {
        self::assertSame(['fields' => ['', '', ''], 'left' => 0], self::$facts['reportAnotherAccount']);
        self::assertSame(['', '', ''], self::$facts['reportBackToTheFirst']);
        self::assertSame(0, self::$facts['reportSignedOutWeb']);
        self::assertSame(['', '', ''], self::$facts['reportSignedInAgain']);
        self::assertSame(0, self::$facts['reportSignedOutApp']);
    }

    public function testAnAnswerToACommentStaysAnAnswerToIt(): void
    {
        self::assertSame(['words' => 'Thank you', 'parent' => 'c1', 'chip' => 'Replying to Ada', 'send' => true], self::$facts['reply']);
        self::assertSame(['words' => 'Thank you', 'parent' => '', 'chip' => '', 'send' => true], self::$facts['replyTakenBack']);
    }

    public function testNothingIsSentTwice(): void
    {
        self::assertSame('', self::$facts['sent']);
        self::assertSame('Once is enough', self::$facts['refused']);
        self::assertSame('', self::$facts['noAnswer'], 'It may have been sent');
    }

    /**
     * Refused, because the two have a conversation: the words wait in that one, and only until they were sent
     */
    public function testARefusedFirstMessageGoesOnInTheConversation(): void
    {
        self::assertSame('Is it complete?', self::$facts['refusedForm']);
        self::assertSame('Is it complete?', self::$facts['goesOnThere']);
        self::assertSame('', self::$facts['backAfterSending'], 'Back to the refused form does not keep them again');
        self::assertSame('', self::$facts['firstPlace'], 'Not in two places');
    }

    /**
     * Feedback: the words name the page they were written on; its pictures do not come back, one line says so
     */
    public function testFeedbackKeepsItsWordsAndAsksForThePicturesAgain(): void
    {
        $draft = static fn (string $words, string $page, bool $again): array => ['words' => $words, 'page' => $page, 'again' => $again];

        self::assertSame($draft('The filter', '/en/puzzle', false), self::$facts['feedback']);
        self::assertSame($draft('The filter', '/en/puzzle', false), self::$facts['feedbackPicture']);
        self::assertSame($draft('The filter', '/en/puzzle', true), self::$facts['feedbackPictureGone']);
        self::assertSame($draft('The filter', '/en/puzzle', true), self::$facts['feedbackStillGone']);
        self::assertSame($draft('The filter', '/en/puzzle', false), self::$facts['feedbackPictureTakenOut']);
        self::assertSame($draft('', '/en/events', false), self::$facts['feedbackSent']);
        self::assertSame($draft('Refused, and more', '/en/events', false), self::$facts['feedbackRefused']);
        self::assertSame($draft('Refused, and more', '/en/events', true), self::$facts['feedbackRefusedLeft']);
        self::assertSame(['left' => 1], self::$facts['feedbackWaiting'], 'Send waits for the picture: nothing is sent yet');
        self::assertSame(['left' => 0], self::$facts['feedbackWaited'], 'Then it goes by itself');
    }

    public function testAQuestionAboutAPuzzleComesBackWithItsCounter(): void
    {
        self::assertSame(['words' => 'Is the sky all one?', 'counter' => '19 / 20'], self::$facts['question']);
        self::assertSame(['words' => '', 'counter' => ''], self::$facts['questionOtherPuzzle']);
        self::assertSame(0, self::$facts['questionSignedOut']);
    }

    public function testAnotherAccountNeverSeesThem(): void
    {
        self::assertSame(['words' => '', 'left' => 0], self::$facts['anotherAccount']);
        self::assertSame('', self::$facts['backToTheFirst'], 'Gone for good once another account was here');
        self::assertSame(0, self::$facts['signedOutWeb']);
        self::assertSame('After it', self::$facts['afterTheSignOut']);
        self::assertSame(1, self::$facts['appSameAccount'], 'Only the membership changed');
        self::assertSame(0, self::$facts['appSignedOut']);
    }

    public function testTheyGoAfterADayAndABrowserWithoutStorageOnlyForgets(): void
    {
        self::assertSame('Yesterday', self::$facts['sameDay']);
        self::assertSame(0, self::$facts['afterADay']);
        self::assertSame(['words' => 'No room', 'parent' => '', 'chip' => '', 'send' => true], self::$facts['noStorage']);
    }
}
