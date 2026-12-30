<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Add as a new artist" is the card at the end of the list, as for brands and puzzles: on top it was the easy tap that made an
 * artist twice. The real controller and Tom Select in jsdom (tests/artist-picker-harness.mjs).
 */
final class ArtistPickerScriptTest extends TestCase
{
    public function testTheArtistsThereAreStandAboveANewOne(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/artist-picker-harness.mjs']);
        $process->setInput(json_encode([
            ['typed' => 'mar', 'create' => true],
            ['typed' => 'Iris  <b>', 'create' => true],
            // The moderators' "merge into": only artists there are
            ['typed' => 'mar', 'create' => false],
            ['typed' => 'Iris', 'create' => false],
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        self::assertSame([
            ['rows' => ['*Maren Fold', 'Mara Inkwell', '+Add as a new artist: mar'], 'nobody' => null, 'taken' => ['a2']],
            ['rows' => ['*+Add as a new artist: Iris <b>'], 'nobody' => null, 'taken' => ['new:Iris <b>']],
            ['rows' => ['*Maren Fold', 'Mara Inkwell'], 'nobody' => null, 'taken' => ['a2']],
            ['rows' => [], 'nobody' => 'Nobody', 'taken' => []],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
