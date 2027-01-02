<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "What did you solve?" while the result form is filled in (docs/features/bag-question.md): the real controller in jsdom
 * (tests/bag-question-harness.mjs). What is saved is BagQuestionTest's.
 */
final class BagQuestionScriptTest extends TestCase
{
    private const array START = ['bag' => null, 'pieces' => null, 'row' => null, 'again' => null, 'here' => null, 'newFields' => false, 'photoNeeded' => false, 'photoWords' => false, 'mistake' => true];

    public function testTheFormFollowsTheAnswer(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/bag-question-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();
        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(self::START, $facts['start']);
        self::assertSame([...self::START, 'bag' => 'new', 'pieces' => 3000], $facts['oneBag'], 'not said which: never judged as the whole');
        $solved = [...self::START, 'bag' => 'id-a', 'pieces' => 3000, 'row' => ['Bag A', '3000 pieces', 'a.jpg'], 'again' => 'You solved Bag A already.', 'mistake' => false];
        self::assertSame($solved, $facts['solvedBag']);
        self::assertSame([...self::START, 'bag' => 'new', 'pieces' => 3000, 'newFields' => true, 'photoNeeded' => true, 'photoWords' => true, 'mistake' => false], $facts['newBag']);
        self::assertSame($facts['newBag'], $facts['newBagWithTheOtherPlace']);
        self::assertSame([...self::START, 'bag' => 'id-c', 'pieces' => 2500, 'row' => ['Bag C', '2500 pieces', null], 'here' => 'Bag C is here already.', 'mistake' => false], $facts['typedKnown']);
        self::assertSame([...self::START, 'newFields' => true, 'mistake' => false], $facts['whole'], 'the whole needs no photo');

        // The question belongs to one puzzle and goes with it; only a big one picked from the list is asked about
        self::assertSame([['card', true]], $facts['samePuzzle']);
        self::assertSame([['picker', true]], $facts['changeOpened'], 'one question in the form, where it is seen');
        self::assertSame([$facts['newBag'], 'G', 2], $facts['answerCameAlong']);
        self::assertSame(0, $facts['askedSoFar']);
        self::assertSame([...self::START, 'bag' => 'id-c', 'pieces' => 2500, 'row' => ['Bag C', '2500 pieces', null], 'mistake' => false], $facts['tappedThere']);
        self::assertSame([['picker', true]], $facts['saidAgain']);
        self::assertSame([], $facts['smallPuzzle']);
        self::assertSame([['picker', true]], $facts['bigPuzzle']);
        self::assertSame([['picker', true]], $facts['firstPuzzleAgain'], 'the card is gone, the list asks');
        self::assertSame([], $facts['noPuzzle']);
        self::assertCount(2, (array) $facts['asked']);

        self::assertSame([
            'above' => ['field'],
            'below' => ['field'],
            'inSight' => [],
            'answersUnderTheEnd' => ['field'],
            'byTheList' => [],
            'saidAgain' => ['field'],
            'whileTyping' => [],
            'takenByHand' => [],
            'takenBeforeTheAnswer' => [],
            'fingerRestsOnIt' => [],
            'theTapItself' => ['field'],
            'fingerFromBefore' => ['field'],
            'movedUnderTheFinger' => 0,
            'pageStillMoves' => ['field'],
            'littleRoom' => ['picker'],
        ], $facts['sight'], 'brought into sight once after a choice, never by itself');
    }
}
