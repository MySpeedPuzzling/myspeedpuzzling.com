<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Twig\Environment;

/**
 * The order of a list after a filter was switched on (assets/dropdown_after_redraw.js): the live library kept the button, which has an
 * id, and made a new list beside it, while Bootstrap went on opening the old one - the button was dead until the page was loaded again
 * (a player's results, 2027-01-01). tests/dropdown-after-redraw-harness.mjs; every scenario must report "ok".
 */
final class DropdownAfterRedrawScriptTest extends KernelTestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/dropdown-after-redraw-harness.mjs']);
        $process->setInput(json_encode(['before' => $this->lineUnderThePills(null), 'after' => $this->lineUnderThePills('resetFilters')], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(5, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    private function lineUnderThePills(null|string $clear): string
    {
        $twig = self::getContainer()->get(Environment::class);

        return $twig->createTemplate(<<<'TWIG'
            {{ include('filters/_row_end.html.twig', {
                count: '12 results',
                count_attributes: {id: 'solved-puzzles-count'},
                clear: clear,
                after: include('filters/_sort.html.twig', {chosen: 'Newest', choices: [
                    {label: 'Newest', chosen: true, attributes: {'data-live-sort-param': 'newest'}},
                    {label: 'Fastest', chosen: false, attributes: {'data-live-sort-param': 'fastest'}},
                ]}),
            }) }}
            TWIG)->render(['clear' => $clear]);
    }
}
