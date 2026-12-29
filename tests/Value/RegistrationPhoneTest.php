<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RegistrationPhone;

/** The same cases as `phone numbers` of tests/participants-sheet-core/changes.mjs */
final class RegistrationPhoneTest extends TestCase
{
    #[DataProvider('provideNumbers')]
    public function testANumberIsKeptAsWrittenAndRefusedOnlyWhenItCannotBeOne(null|string $typed, null|string|false $kept): void
    {
        self::assertSame($kept, RegistrationPhone::read($typed));
    }

    /**
     * @return iterable<string, array{null|string, null|string|false}>
     */
    public static function provideNumbers(): iterable
    {
        yield 'nothing' => [null, null];
        yield 'spaces' => ["  \u{00A0} ", null];
        yield 'as people write it' => [' +00 (0)12 345-67.89 ', '+00 (0)12 345-67.89'];
        yield 'with a slash' => ['0123/456 789', '0123/456 789'];
        yield 'a long one' => ['0000 (0) 1234 5678 90 12', '0000 (0) 1234 5678 90 12'];
        yield 'from a Japanese keyboard' => ['０９０ー１２３４－５６７８', '090-1234-5678'];
        yield 'with minus signs' => ['090−1234−5678', '090-1234-5678'];
        yield 'another dash, a narrow space and a mark nobody sees' => ["\u{202A}012\u{2013}345\u{202F}678\u{202C}", '012-345 678'];
        yield 'short' => ['12345', false];
        yield 'too many digits' => ['1234567890123456789', false];
        yield 'too long' => ['1 2 3 4 5 6 7 8 9 0 1 2 3 4 5 6 7', false];
        yield 'an address' => ['robin@example.com', false];
        yield 'words' => ['012 345 678 evenings', false];
        yield 'markup' => ['<b>012345678</b>', false];
    }
}
