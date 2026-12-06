<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/collections/home-collection/README.md "Your copy" - the real controller of the copies stepper
 * (assets/controllers/copies_stepper_controller.js, real Stimulus) in jsdom (tests/copies-stepper-harness.mjs): − / +
 * step the number the form posts within 1-99, the buttons are disabled at the ends, the keyboard is never dropped.
 * What the server accepts is YourCopyTest's.
 */
final class CopiesStepperScriptTest extends TestCase
{
    public function testTheButtonsStepTheNumberTheFormPosts(): void
    {
        ['steps' => $facts] = $this->scenarios(['steps']);

        self::assertSame(['value' => '1', 'less' => true, 'more' => false], $facts['start']);
        self::assertSame(['value' => '3', 'less' => false, 'more' => false], $facts['twice']);
        self::assertSame(['value' => '2', 'less' => false, 'more' => false], $facts['back']);
        // A step is heard like a typed change, and the number belongs to the form it sits outside of
        self::assertSame(1, $facts['changes']);
        self::assertSame('2', $facts['formValue']);
    }

    public function testAtTheEndsTheButtonStopsAndTheFocusMovesToTheOther(): void
    {
        ['ends' => $facts] = $this->scenarios(['ends']);

        self::assertSame(['value' => '99', 'less' => false, 'more' => true], $facts['top']);
        self::assertTrue($facts['focusAtTop']);
        self::assertSame(['value' => '99', 'less' => false, 'more' => true], $facts['stillTop']);
        self::assertSame(['value' => '1', 'less' => true, 'more' => false], $facts['bottom']);
        self::assertTrue($facts['focusAtBottom']);
    }

    public function testTypingKeepsTheButtonsInStep(): void
    {
        ['typed' => $facts] = $this->scenarios(['typed']);

        self::assertSame(['value' => '99', 'less' => false, 'more' => true], $facts['ninetyNine']);
        self::assertSame(['value' => '1', 'less' => true, 'more' => false], $facts['one']);
        // Nothing typed: both buttons work, + starts from one
        self::assertSame(['value' => '', 'less' => false, 'more' => false], $facts['empty']);
        self::assertSame(['value' => '1', 'less' => true, 'more' => false], $facts['fromEmpty']);
        // Over the top: + stops there, the server answers the number with its message
        self::assertSame(['value' => '150', 'less' => false, 'more' => true], $facts['over']);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/copies-stepper-harness.mjs']);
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
