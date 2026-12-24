<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A Live component whose request was cut off (weak network, offline) answers again and says so, and nothing is sent a
 * second time by itself (assets/live_lost_request.js; tests/live-lost-request-harness.mjs runs the real live library).
 */
final class LiveLostRequestScriptTest extends TestCase
{
    public function testALostRequestEndsAndIsSaidOnce(): void
    {
        self::assertSame([
            'asking' => 'true',
            // The part is free again, what was typed stays, no error window of the library
            'view' => ['busy' => null, 'typed' => 'cat', 'messages' => ['View lost'], 'window' => false],
            'typedOn' => [['Search', ['search' => 'cats']]],
            'oneMessage' => ['View lost'],
            // The lost action is not in any later request, what was typed before is
            'action' => ['sent' => [['Search/save', ['search' => 'cats!']]], 'messages' => ['Action lost']],
            'afterAction' => [['Search', ['search' => 'dog']]],
            'answered' => ['text' => 'dogs', 'busy' => null],
            // Typed while the lost one was on its way: goes out once
            'queued' => [['Search', ['search' => 'a']], ['Search', ['search' => 'ab']]],
            // A part with words of its own; a render or a poll nobody asked for
            'own' => [],
            'byItself' => ['messages' => [], 'busy' => null],
            'tapOnPolling' => ['Action lost'],
            // The multi-scan tray sends its scan again after an error: it never hears of a lost one
            'scan' => ['heard' => 0, 'busy' => 'true', 'messages' => []],
            'leaving' => [],
            'stayed' => ['View lost'],
            'gone' => [],
        ], $this->harness());
    }

    /**
     * Pins why the script exists: once the library ends a lost request by itself (symfony/ux#1986) this fails and the
     * script can go
     */
    public function testWithoutTheScriptTheComponentStaysBusyForGood(): void
    {
        self::assertSame([
            'asking' => 'true',
            'view' => ['busy' => 'true', 'typed' => 'cat', 'messages' => [], 'window' => false],
            'typedOn' => [],
        ], $this->harness('without'));
    }

    /**
     * @return array<mixed>
     */
    private function harness(string ...$arguments): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/live-lost-request-harness.mjs', ...$arguments]);
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return $facts;
    }
}
