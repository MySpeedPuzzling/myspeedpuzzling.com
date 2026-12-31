<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The brand and artist pickers of the filters (assets/controllers/marketplace_brand_filter_controller.js) keep the
 * field's empty option. Without it the copy of the page the apps show on Back could not say "nothing chosen": the
 * browser took the first brand and the profile's results came back filtered by it (2026-12-25).
 */
final class BrandFilterPickerScriptTest extends TestCase
{
    #[TestWith([null, true, '', null])]
    #[TestWith([null, false, '', null])]
    #[TestWith(['Harbour Press', false, 'Harbour Press', 'Harbour Press (2)'])]
    public function testBackInTheAppsBringsWhatWasChosenAndNothingElse(null|string $chosen, bool $leftFirst, string $value, null|string $shown): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/brand-filter-picker-harness.mjs']);
        $process->setInput(json_encode(['chosen' => $chosen, 'leftFirst' => $leftFirst], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array{before: array<string, mixed>, restored: array{value: string, first: string}, after: array{value: string, shown: null|string, placeholder: string, offered: list<string>}, listed: list<array{string, string, null|string}>} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($result['before'], $result['after']);
        self::assertSame(['value' => $value, 'first' => ''], $result['restored']);
        self::assertSame($value, $result['after']['value']);
        self::assertSame($shown, $result['after']['shown']);
        self::assertSame('Search by name...', $result['after']['placeholder']);
        self::assertEqualsCanonicalizing(['Trefl', 'Harbour Press'], $result['after']['offered'], 'the empty option is no row of the list');
        // The list has the shared rows, the chosen brand above stays a line of text
        self::assertEqualsCanonicalizing([['Trefl', '6 offers', '/trefl.png'], ['Harbour Press', '2 offers', null]], $result['listed']);
    }
}
