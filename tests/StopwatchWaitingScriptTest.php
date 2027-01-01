<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The page of somebody else's stopwatch (assets/controllers/stopwatch_waiting_controller.js): it asks for itself again when its own
 * stopwatch changed or the phone slept, and for the one it goes on as after "Back to 0:00"
 */
final class StopwatchWaitingScriptTest extends TestCase
{
    public function testWhenItAsksAgain(): void
    {
        $facts = $this->scenarios(['news', 'slept', 'notJoined', 'screen']);
        $itself = ['/en/stopwatch/one', 'replace'];

        self::assertSame(['others' => 0, 'visited' => [$itself, ['/en/stopwatch/three', 'replace']]], $facts['news']);
        self::assertSame(['glance' => 0, 'visited' => [$itself, $itself]], $facts['slept']);
        self::assertSame(['visited' => []], $facts['notJoined']);
        self::assertSame(['on' => [true, 1], 'off' => [false, 0], 'again' => [true, 1], 'left' => 0, 'visited' => []], $facts['screen'], 'the screen stays on until they say otherwise or leave');
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/stopwatch-waiting-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return array_combine($names, $answers);
    }
}
