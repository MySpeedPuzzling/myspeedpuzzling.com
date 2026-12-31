<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What a sent form shows (assets/sending.js, assets/button_ring.js): a ring in the tapped button once the answer takes longer
 * than a blink, no second tap, the button as it was after a refusal, no ring in a page that comes back, and the words when
 * there is no connection - the real Turbo in jsdom, tests/sending-harness.mjs. The same for a link that
 * brings a list's next rows into a frame (assets/frame_more.js). Every scenario must report "ok".
 */
final class SendingScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/sending-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(15, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    public function testNoButtonChangesItsWordsWhileItWorks(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig')->contains('/data-loading-text|data-turbo-submits-with/') as $template) {
            $found[] = $template->getRelativePathname();
        }

        self::assertSame([], $found, 'The ring comes by itself. Words for a screen reader only: data-working-words (docs/design-system/buttons.md "While it works")');
    }
}
