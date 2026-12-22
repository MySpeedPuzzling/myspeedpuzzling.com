<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\EanList;

/**
 * The add form's own check of a typed barcode (assets/typed_barcode.js) against the server's
 * (EanList::isAcceptedNewCode()): what the field takes must never be refused when the form is saved. One list for both.
 */
final class TypedBarcodeCheckTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/add-form-lists-harness.mjs';

    // Typed text => state of the field
    private const array CODES = [
        '' => 'empty',
        'abc' => 'empty',
        '4005556149322' => 'complete',
        '4 005556 149322' => 'complete',
        '400-5556-149322' => 'complete',
        '４００５５５６１４９３２２' => 'complete',
        '4005556149323' => 'wrong',
        '4005556143922' => 'wrong',
        // Two neighbours swapped that differ by 5: the one mix-up a check digit cannot see
        '4005556194322' => 'complete',
        '625012850605' => 'complete',
        '0625012850605' => 'complete',
        '625012850606' => 'wrong',
        '96385074' => 'complete',
        '9638-5074' => 'complete',
        '01234565' => 'complete',
        '96385075' => 'wrong',
        // Right check digits that no barcode is stored with: too many leading zeros
        '00000123457' => 'length',
        '0000123456784' => 'wrong',
        '00000017' => 'wrong',
        '0000000000000' => 'wrong',
        '00000000' => 'wrong',
        // Ravensburger's 4005555011897 read without two zeros keeps a right check digit
        '045555011897' => 'wrong',
        '0045555011897' => 'wrong',
        // A carton's code, a UPC-A without its first zero (the server takes it, the field waits for the 12th digit)
        '14005556149329' => 'length',
        '04005556149322' => 'length',
        '45555011897' => 'length',
        '400555614' => 'length',
    ];

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testTheFieldTakesNothingTheFormWouldRefuse(): void
    {
        $typed = array_map(strval(...), array_keys(self::CODES));

        // Every last digit of a few beginnings too: exactly the server's answer
        foreach (['400555614932', '62501285060', '9638507', '000012345678', '00045678901', '0012345', '004555501189'] as $beginning) {
            foreach (range(0, 9) as $digit) {
                $typed[] = $beginning . $digit;
            }
        }

        /** @var list<array{digits: string, state: string}> $answers */
        $answers = ScriptHarnessProcess::run(self::HARNESS, ['check' => $typed]);
        self::assertCount(count($typed), $answers);

        foreach ($typed as $index => $text) {
            ['digits' => $digits, 'state' => $state] = $answers[$index];

            if (isset(self::CODES[$text])) {
                self::assertSame(self::CODES[$text], $state, "“{$text}”");
            }

            if (in_array(strlen($digits), [8, 12, 13], true)) {
                self::assertSame(EanList::isAcceptedNewCode($digits), $state === 'complete', "“{$text}” - the form and the field disagree");
            }
        }
    }
}
