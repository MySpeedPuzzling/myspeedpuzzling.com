<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The pickers that add a puzzle list the member's default collection first, with its badge, and the others in the order of
 * the library (docs/features/collections/default-collection.md, types-and-look.md "Library page"); a picker without a
 * default (Move) keeps the library's order. That order itself is the server's: CollectionOrderOnPagesTest.
 */
final class CollectionPickerDefaultScriptTest extends TestCase
{
    public function testTheDefaultGoesFirstAndTheRestKeepTheirOrder(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $library = ['shelf', 'main', 'training', 'attic'];
        $process = new Process([$node, __DIR__ . '/collection-picker-default-harness.mjs']);
        $process->setInput((string) json_encode([
            ['default' => 'training', 'options' => $library],
            ['default' => 'main', 'options' => $library],
            ['default' => 'shelf', 'options' => $library],
            ['default' => null, 'options' => $library],
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        self::assertSame([
            ['training (Default)', 'shelf', 'main', 'attic'],
            ['main (Default)', 'shelf', 'training', 'attic'],
            ['shelf (Default)', 'main', 'training', 'attic'],
            $library,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
