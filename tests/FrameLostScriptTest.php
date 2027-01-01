<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A frame whose content is another one after a choice or a letter typed says so when its answer does not come (assets/frame_lost.js),
 * with the real Turbo in jsdom (tests/frame-lost-harness.mjs). Every scenario must report "ok".
 */
final class FrameLostScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/frame-lost-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(7, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    public function testOnlyTheseFramesTakePart(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig')->contains('data-says-lost')->sortByName() as $template) {
            $found[] = $template->getRelativePathname();
        }

        // Never the embed of a league or the public standings: their markup is somebody else's page, or compared with a stored one
        self::assertSame(['event_collection/add.html.twig', 'league/detail.html.twig', 'shared_collection/add.html.twig'], $found);
    }
}
