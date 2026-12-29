<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The button of the "Same box" tab while a card waits (same_box_controller.js, puzzle-report/_same_box_form.html.twig):
 * without a tick it agrees with the card, or is gone for whoever did, with one it sends what is new.
 */
final class SameBoxScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/same-box-harness.mjs';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testTheButtonSaysWhatItSends(): void
    {
        self::assertSame(['Same in mine', 'Send', 'Same in mine'], $this->steps('data-picked="Send" data-nothing-picked="Same in mine"', 'Same in mine'));
        self::assertSame([null, 'Send', null], $this->steps('data-picked="Send" data-nothing-picked="" hidden', ''));
        self::assertSame(['Send', 'Send', 'Send'], $this->steps('', 'Send'), 'nothing waits, or a moderator');
    }

    public function testTheFieldIsEmptyOnceTheLastFoundPuzzleMovedUp(): void
    {
        self::assertSame(['Lake', '', 'Harbour'], ScriptHarnessProcess::run(self::HARNESS, ['found' => ['first', 'second']]), 'never what is typed meanwhile');
    }

    public function testWhatWasFoundIsNotLeftUnderTheKeyboard(): void
    {
        $moved = static fn (array $strip): mixed => ScriptHarnessProcess::run(self::HARNESS, ['strip' => $strip]);

        self::assertSame(103, $moved(['seen' => [101, 266], 'field' => [212, 256], 'result' => [272, 460]]), 'an iPhone: the field goes to the top');
        self::assertSame(103, $moved(['seen' => [101, 700], 'field' => [212, 256], 'result' => [272, 460], 'view' => 330]), 'a keyboard over the window');
        self::assertSame(0, $moved(['seen' => [101, 700], 'field' => [212, 256], 'result' => [272, 460]]), 'in sight: nothing moves');
        self::assertSame(0, $moved(['seen' => [101, 382], 'field' => [199, 243], 'result' => [259, 391]]), 'an Android phone: most of it is in sight');
        self::assertSame(0, $moved(['seen' => [101, 266], 'field' => [105, 149], 'result' => [165, 353]]), 'at the top already');
    }

    private function steps(string $button, string $words): mixed
    {
        return ScriptHarnessProcess::run(self::HARNESS, ['button' => $button, 'words' => $words]);
    }
}
