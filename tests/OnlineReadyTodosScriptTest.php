<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Twig\Environment;

/**
 * The short things of Get ready and the lobby, and "Can't hear?" (docs/features/online-competitions/venue-parts.md §2 "As
 * built: four short things") on the markup the page renders, under node + jsdom: tests/online-ready-todos-harness.mjs -
 * which rows a screen has, one open at a time, the test sound on the hosts' voice path only (the beeps' one plays through
 * an iPhone's silent mode), the answer to the time-lapse, the help that never covers Finished, the hosts' screens kept on.
 */
final class OnlineReadyTodosScriptTest extends KernelTestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        self::bootKernel();
        $container = self::getContainer();
        $container->get('request_stack')->push(Request::create('/en/compete/x'));
        $twig = $container->get(Environment::class);
        $rows = '';

        foreach (['checklist', 'lobby'] as $place) {
            foreach (['camera', 'calls', 'sound', 'emptyMat', 'timelapse'] as $name) {
                $rows .= $twig->render('compete/_todo_row.html.twig', ['name' => $name, 'place' => $place, 'broadcast_line' => true]);
            }
        }

        $process = new Process([$node, __DIR__ . '/online-ready-todos-harness.mjs']);
        $process->setInput(json_encode([
            'rows' => $rows,
            'line' => $twig->render('compete/_calls_line.html.twig', ['broadcast_line' => false]),
            'row' => $twig->render('compete/_hosts_row.html.twig', ['place' => 'running']),
            'help' => $twig->render('compete/_hear_help.html.twig'),
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(19, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
