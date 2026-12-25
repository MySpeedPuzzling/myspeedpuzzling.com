<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\HistoryPerson;
use SpeedPuzzling\Web\Results\LendBorrowHistoryItem;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\TransferType;

/**
 * What a row of the lending history says to the player who reads it
 */
final class LendBorrowHistoryItemTest extends TestCase
{
    private const string ME = '018d0000-0000-0000-0000-00000000000a';

    /** @return iterable<string, array{TransferType, null|HistoryPerson, null|HistoryPerson, null|HistoryPerson, null|string}> */
    public static function provideHandOvers(): iterable
    {
        $me = new HistoryPerson(strtoupper(self::ME), 'Me');
        $noah = new HistoryPerson('018d0000-0000-0000-0000-00000000000b', 'Noah');
        $grandpa = new HistoryPerson(null, 'Opa Heinz');

        // A first loan is kept without a giver
        yield 'I lent it' => [TransferType::InitialLend, null, $grandpa, $me, 'lent'];
        yield 'I borrowed it' => [TransferType::InitialLend, null, $me, $noah, 'borrowed'];
        yield 'I borrowed it from a club' => [TransferType::InitialLend, null, $me, null, null];
        yield 'mine went on between two others' => [TransferType::Pass, $noah, $grandpa, $me, 'passed'];
        yield 'I passed it on' => [TransferType::Pass, $me, $noah, $grandpa, 'passed_by_you'];
        yield 'it was passed on to me' => [TransferType::Pass, $noah, $me, $grandpa, 'passed_to_you'];
        yield 'it came back to me' => [TransferType::Return, $noah, $me, $me, 'returned'];
        yield 'I gave it back' => [TransferType::Return, $me, $noah, $noah, 'returned_by_you'];
        yield 'I gave it back, only the owner is known' => [TransferType::Return, $me, null, $grandpa, 'returned_by_you'];
        yield 'I gave it back to a club' => [TransferType::Return, $me, null, null, null];
    }

    #[DataProvider('provideHandOvers')]
    public function testTheSentence(TransferType $type, null|HistoryPerson $from, null|HistoryPerson $to, null|HistoryPerson $owner, null|string $sentence): void
    {
        $item = new LendBorrowHistoryItem('transfer', null, null, null, null, null, null, $type, $from, $to, $owner, TestClock::now(), true);

        self::assertSame($sentence, $item->sentenceFor(self::ME));
    }
}
