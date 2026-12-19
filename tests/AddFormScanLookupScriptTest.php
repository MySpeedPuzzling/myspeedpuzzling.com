<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The add form after the camera read a barcode (time_form_autocomplete_controller.js, docs/features/barcode-scanner/
 * README.md "The add form after a read"): the scanner sheet closes with the read, not once the lookup has answered.
 * It stayed open and empty when the lookup failed - a phone without connection (Android app, 2026-12-18) - and the
 * code was lost. Now a slow lookup says "Looking up …", one without an answer is given up after 15 s, and a failed one
 * names the code with "Try again". The real controller in jsdom on a virtual clock (tests/add-form-lists-harness.mjs,
 * one node process for the class - ScriptHarnessProcess).
 */
final class AddFormScanLookupScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/add-form-lists-harness.mjs';
    private const string CODE = '4005556149988';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideLookupsWithoutAnAnswer(): iterable
    {
        yield 'no connection' => [['network' => true, 'delayMs' => 800]];
        yield 'nothing ever comes' => [['hang' => true]];
        yield 'a page instead of the answer' => [['status' => 200, 'html' => true]];
        yield 'a server error' => [['status' => 500, 'body' => null]];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('provideLookupsWithoutAnAnswer')]
    public function testTheSheetClosesWithTheReadAndAFailedLookupOffersTryAgain(array $answer): void
    {
        $facts = $this->scenario([
            'name' => 'failed',
            'eanAnswers' => [$answer, ['status' => 200, 'body' => ['puzzles' => [], 'brands' => []]]],
            'tapTryAgain' => true,
        ]);

        self::assertTrue($this->step($facts, 'opened')['sheetOpen']);
        // Closed at the read, before any answer - never left open and empty
        self::assertFalse($this->step($facts, 'rightAfterRead')['sheetOpen']);
        self::assertSame(1, $facts['closedTimes'], 'closing tells the scanner to let go of the camera (hidden.bs.modal)');

        $settled = $this->step($facts, 'settled');
        self::assertFalse($settled['sheetOpen']);
        self::assertSame('Could not look up ' . self::CODE . '.Try again', $settled['message']);
        self::assertSame('warning', $settled['messageLook']);
        self::assertTrue($settled['tryAgain']);
        self::assertFalse($settled['spinner']);

        // One tap asks again - no camera needed - and the answer is handled as always
        $again = $this->step($facts, 'afterTryAgain');
        self::assertSame(2, $again['lookups']);
        self::assertSame('Puzzle with EAN ' . self::CODE . ' not found.', $again['message']);
        self::assertSame(self::CODE, $again['ean']);
        self::assertTrue($again['newPuzzleShown']);
        self::assertFalse($again['tryAgain']);
    }

    public function testASlowLookupSaysLookingUpAndAQuickOneDoesNot(): void
    {
        $slow = $this->scenario(['name' => 'slow', 'eanAnswers' => [['hang' => true]]]);
        $looking = $this->step($slow, 'whileLookingUp');
        self::assertFalse($looking['sheetOpen']);
        self::assertSame('Looking up ' . self::CODE . ' …', $looking['message']);
        self::assertSame('quiet', $looking['messageLook']);
        self::assertTrue($looking['spinner']);
        // Given up after 15 s
        self::assertTrue($this->step($slow, 'settled')['tryAgain']);

        $quick = $this->scenario([
            'name' => 'quick',
            'eanAnswers' => [['status' => 200, 'body' => ['puzzles' => [], 'brands' => []]]],
            'waitAfterReadMs' => 100,
        ]);
        $after = $this->step($quick, 'rightAfterRead');
        self::assertFalse($after['sheetOpen']);
        self::assertSame('Puzzle with EAN ' . self::CODE . ' not found.', $after['message']);
        self::assertSame(self::CODE, $after['ean']);
        self::assertSame(0, $quick['consoleErrors']);
    }

    /**
     * Bootstrap ignores hide() while the sheet still fades in: a code read in that window (the box already in front of
     * the camera) closes it once it is shown - otherwise the camera stopped and the sheet stayed open and empty
     */
    public function testACodeReadWhileTheSheetFadesInClosesItOnceShown(): void
    {
        $facts = $this->scenario([
            'name' => 'fade',
            'readDuringFade' => true,
            'eanAnswers' => [['status' => 200, 'body' => ['puzzles' => [], 'brands' => []]]],
            'waitAfterReadMs' => 100,
        ]);

        self::assertTrue($this->step($facts, 'readDuringFade')['sheetOpen']);
        self::assertFalse($this->step($facts, 'afterFade')['sheetOpen']);
        self::assertSame(1, $facts['closedTimes']);
        self::assertSame(self::CODE, $this->step($facts, 'settled')['ean']);
    }

    public function testAnOldLookupAnsweringAfterTheScannerWasOpenedAgainIsNotShown(): void
    {
        $facts = $this->scenario([
            'name' => 'stale',
            'eanAnswers' => [['status' => 200, 'delayMs' => 3000, 'body' => ['puzzles' => [], 'brands' => []]]],
            'waitAfterReadMs' => 100,
            'reopenWhileLooking' => 5000,
        ]);

        $reopened = $this->step($facts, 'reopened');
        self::assertTrue($reopened['sheetOpen']);
        self::assertNull($reopened['message']);

        $after = $this->step($facts, 'afterOldAnswer');
        self::assertTrue($after['sheetOpen']);
        self::assertNull($after['message']);
        self::assertSame('', $after['ean']);
        self::assertFalse($after['newPuzzleShown']);
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array<string, mixed>
     */
    private function scenario(array $scenario): array
    {
        $facts = ScriptHarnessProcess::run(self::HARNESS, ['page' => ['scanner' => true]] + $scenario);
        self::assertIsArray($facts);

        /** @var array<string, mixed> $facts */
        return $facts;
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private function step(array $facts, string $name): array
    {
        $step = $facts[$name] ?? null;
        self::assertIsArray($step, $name);

        /** @var array<string, mixed> $step */
        return $step;
    }
}
