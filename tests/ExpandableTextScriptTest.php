<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Show more" under a cut text (assets/controllers/expandable_text_controller.js). A list has one in every row with a comment:
 * all heights are read before the first toggle changes, or the browser lays the whole list out again for every row.
 */
final class ExpandableTextScriptTest extends TestCase
{
    public function testAllHeightsAreReadBeforeAnythingChangesAndBothBeforeThePagesPlaceIsSet(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        // Fits, is cut, is cut but came back open from the cache, fits
        $texts = [['height' => 40, 'open' => false], ['height' => 90, 'open' => false], ['height' => 60, 'open' => true], ['height' => 60, 'open' => false]];
        $process = new Process([$node, __DIR__ . '/expandable-text-harness.mjs']);
        $process->setInput(json_encode(['texts' => $texts], JSON_THROW_ON_ERROR));
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $cutOrOpen = [false, true, true, false];
        self::assertSame([
            'observers' => 1,
            // At once with the page, not with its first picture: Back sets the page's place in between, and a list with many
            // "Show more" still to go stood on another row (2026-12-29)
            'first' => ['read', 'read', 'read', 'change', 'change'],
            'atFirst' => $cutOrOpen,
            'observed' => ['read', 'read', 'read'],
            'whenThePlaceIsSet' => $cutOrOpen,
            'readsOnBack' => 3,
            'turned' => [true, true, true, false],
            'left' => 3,
        ], $facts);
    }
}
