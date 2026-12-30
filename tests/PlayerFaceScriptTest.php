<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The round face of the pickers (assets/player_face.js): photo, else flag, else letter, and nothing that tells who a private player is
 */
final class PlayerFaceScriptTest extends TestCase
{
    public function testTheFaces(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/player-face-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $said */
        $said = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(4, $said);
        self::assertSame(array_fill_keys(array_keys($said), 'ok'), $said);
    }
}
