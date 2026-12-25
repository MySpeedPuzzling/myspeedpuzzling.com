<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PlainNumber;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A script writes a number exactly as the server does: assets/plain_number.js and PlainNumber say the same in every language.
 */
final class PlainNumberScriptTest extends TestCase
{
    public function testAScriptWritesANumberAsTheServerDoes(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/plain-number-harness.mjs']);
        $process->mustRun();

        $onTheServer = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            foreach ([0, 999, 4141, 99999, 100000, 1234567] as $number) {
                $onTheServer[$locale][] = PlainNumber::format($number, $locale);
            }
        }

        self::assertSame("1\u{00A0}234\u{00A0}567", $onTheServer['en'][5]);
        self::assertSame($onTheServer, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
