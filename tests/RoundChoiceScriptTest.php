<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/competitions-management/registration.md "Per round" - the real controller of "Choose your rounds"
 * (assets/controllers/round_choice_controller.js, real Stimulus) in jsdom (tests/round-choice-harness.mjs). What the
 * server does with the ticks is RoundRegistrationControllerTest's.
 */
final class RoundChoiceScriptTest extends TestCase
{
    public function testTheBarSaysWhatIsAskedForAndWhatIsGivenUp(): void
    {
        ['bar' => $facts, 'sameTime' => $sameTime] = $this->scenarios(['bar', 'sameTime']);

        self::assertSame(['bar' => 'Tick the rounds.', 'canSave' => false], $facts['start']);
        self::assertSame(['bar' => '1 place · 2 waitlists', 'canSave' => true], $facts['added']);
        self::assertSame('1 place · 2 waitlists · You give up: Evening 2', $facts['both']);

        // Said, never in the way - and only of rounds whose time is known
        self::assertSame(['Same time as Evening 2.', 'Same time as Evening 1.', '', ''], $sameTime['all']);
        self::assertSame(['', true], [$sameTime['one'], $sameTime['canSave']]);
    }

    public function testAWholePairOrTeamSaysItselfWhatItTakes(): void
    {
        ['wholeTeams' => $facts] = $this->scenarios(['wholeTeams']);

        self::assertSame('1 pair on the waitlist', $facts['waits']);
        self::assertSame('1 place · 1 pair on the waitlist · 1 team with 4 places · 1 waitlist', $facts['all']);
    }

    public function testAYesToGivingUpAPaidRoundIsToTheRoundsNamed(): void
    {
        ['paid' => $paid, 'paidAhead' => $ahead] = $this->scenarios(['paid', 'paidAhead']);

        self::assertSame(['start' => null, 'one' => 'You paid for Evening 2.', 'answered' => true, 'two' => 'You paid for Evening 1, Evening 2.', 'answeredForTwo' => false, 'required' => true], $paid);
        self::assertSame(['oneLeft' => null, 'nothingLeft' => 'You paid already.'], $ahead);
    }

    public function testRoundsOfANameLetGoOfComeAlongUnlessTheyAreUnticked(): void
    {
        ['letGoOf' => $facts] = $this->scenarios(['letGoOf']);

        self::assertSame(['bar' => '1 place · 1 waitlist', 'question' => null], $facts['again']);
        self::assertSame(['bar' => '1 waitlist · You give up: Evening 1', 'question' => 'You paid for Evening 1.'], $facts['without']);
    }

    /**
     * Without an account: the bar and the red button say it before the server asks (its test: GuestRegistrationControllerTest)
     */
    public function testWithoutARoundTheRegistrationEndsAndTheButtonSaysSo(): void
    {
        ['ends' => $facts, 'adds' => $adds] = $this->scenarios(['ends', 'adds']);

        self::assertSame(['bar' => 'Tick the rounds.', 'button' => 'Save', 'red' => false, 'yes' => false, 'asks' => false], $facts['start']);
        self::assertSame(['bar' => 'Without a round it ends.', 'button' => 'Cancel my registration', 'red' => true, 'yes' => true, 'asks' => false], $facts['none']);
        self::assertSame(['bar' => '1 place · You give up: Evening 1', 'button' => 'Save', 'red' => false, 'yes' => false, 'asks' => false], $facts['another']);
        self::assertSame(['start' => 'Tick the rounds.', 'ticked' => 'You are asking for: 1 place'], $adds);
    }

    /**
     * Two different yeses: the red button is the one to the end, the one to the money stays a box to tick
     */
    public function testTheLastRoundPaidForAsksAboutTheMoneyToo(): void
    {
        ['endsPaid' => $facts] = $this->scenarios(['endsPaid']);

        self::assertSame(['bar' => 'You give up: Night', 'button' => 'Save', 'ends' => false, 'question' => null, 'required' => false, 'answered' => false], $facts['oneLeft']);
        $none = ['bar' => 'Without a round it ends.', 'button' => 'Cancel my registration', 'ends' => true, 'question' => 'You paid for Evening 1.', 'required' => true, 'answered' => false];
        self::assertSame($none, $facts['none']);
        self::assertSame([...$none, 'answered' => true], $facts['answered']);
        self::assertSame(['bar' => 'You give up: Night', 'button' => 'Save', 'ends' => false, 'question' => null, 'required' => false, 'answered' => true], $facts['kept']);
    }

    public function testAFoldedMonthSaysWhatIsTickedInItAndAChipOpensOnlyAShortOne(): void
    {
        ['folds' => $facts] = $this->scenarios(['folds']);

        self::assertSame([[false, null], [false, null]], $facts['start']);
        self::assertSame([[false, '2 ticked'], [false, '1 ticked']], $facts['ticked']);
        self::assertSame([[false, '2 ticked'], [true, null]], $facts['byPlace']);
    }

    public function testARoundBeingGivenUpStaysInSightUnderEveryPlace(): void
    {
        ['places' => $facts] = $this->scenarios(['places']);

        self::assertSame(['shown' => ['Evening 2', 'Night'], 'months' => ['2 rounds']], $facts['harbour']);
        self::assertSame(['shown' => ['Evening 1', 'Evening 2', 'Night', 'Final'], 'months' => ['3 rounds', '1 round']], $facts['everywhere']);
    }

    public function testAPlaceStaysChosenOnTheFormThatCameBackRefused(): void
    {
        ['refused' => $facts] = $this->scenarios(['refused']);

        $harbour = ['chosen' => ['Harbour'], 'shown' => ['Night']];
        self::assertSame([$harbour, $harbour, $harbour], [$facts['before'], $facts['once'], $facts['twice']]);
        self::assertSame(['Evening 1', 'Night'], $facts['everywhere']);
        self::assertSame(['Evening 1', 'Night'], $facts['visit'], 'Not refused: every place');
        self::assertSame(['Night'], $facts['gone']);
    }

    /**
     * The organiser's own questions come and go with the rounds; what was typed stays in them
     */
    public function testAQuestionComesWithItsRound(): void
    {
        ['questions' => $facts] = $this->scenarios(['questions']);

        self::assertSame(['card' => false, 'asked' => [false, false], 'said' => ''], $facts['solo']);
        self::assertSame(['card' => true, 'asked' => [true, true], 'said' => '2 more questions'], $facts['teams']);
        self::assertSame(['marked' => 0, 'changes' => ['small'], 'focused' => 'small'], $facts['back']);
        self::assertSame('more', $facts['more']);
        self::assertSame(['card' => false, 'asked' => [false, false], 'said' => '2 more questions'], $facts['none']);
        self::assertSame(['card' => true, 'asked' => [true, false], 'said' => '1 more question', 'typed' => 'Typed'], $facts['pairs']);
    }

    public function testNotKnownYetAndAnAnswerNeverStandTogether(): void
    {
        ['notKnownYet' => $facts] = $this->scenarios(['notKnownYet']);

        self::assertSame([
            'ticked' => ['', false, true],
            'back' => ['Kim', true, false],
            'space' => [' ', false, true],
            'typed' => ['Sam', false, false],
            'marked' => ['', true, false],
            'asked' => '1',
        ], $facts);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/round-choice-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
