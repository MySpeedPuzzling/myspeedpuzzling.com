<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/pair-team-predictions/README.md "Choose people…" - the real controller of the Team tab
 * (assets/controllers/line_up_people_controller.js, real Stimulus) in jsdom (tests/line-up-people-harness.mjs): chips
 * of the ticked people, their codes as one comma-separated value, the bottom button saying the team's size and on from
 * 2 people, the most a team may have, the filter by name. One node process for the class. What the server makes of the
 * codes is LineUpEstimatesDisplayTest's.
 */
final class LineUpPeopleScriptTest extends TestCase
{
    public function testTheTeamTabSaysWhoIsInTheTeamAndSendsTheirCodes(): void
    {
        $facts = $this->facts();

        self::assertSame(['codes' => '', 'chips' => [], 'label' => 'Tick at least 2 people', 'disabled' => true], $facts['start']);
        self::assertSame(['codes' => 'ANNA', 'chips' => ['Anna'], 'label' => 'Tick at least 2 people', 'disabled' => true], $facts['one'], 'one person is no team');
        self::assertSame(['codes' => 'ANNA,TOM', 'chips' => ['Anna', 'Tomáš'], 'label' => 'Show for your team (3)', 'disabled' => false], $facts['two'], 'the viewer counts');
        self::assertSame(['codes' => 'TOM', 'chips' => ['Tomáš'], 'label' => 'Tick at least 2 people', 'disabled' => true, 'annaTicked' => false], $facts['chipRemoved']);

        // Past the most a line-up may have the rest turn off; a ticked box stays on to untick
        self::assertSame(['codes' => 'ANNA,TOM,EVA,JAN,OLA', 'chips' => ['Anna', 'Tomáš', 'Eva', 'Jan', 'Ola'], 'label' => 'Show for your team (6)', 'disabled' => false, 'piaDisabled' => true, 'annaDisabled' => false], $facts['full']);
        self::assertSame(['piaDisabled' => false], $facts['belowFull']);

        self::assertSame(['shown' => ['Tomáš'], 'noMatch' => false], $facts['filterAccent']);
        self::assertSame(['shown' => ['Zoë'], 'noMatch' => false], $facts['filterUmlaut']);
        self::assertSame(['shown' => [], 'noMatch' => true], $facts['filterNone']);
        self::assertSame(['shown' => ['Anna', 'Tomáš', 'Eva', 'Jan', 'Ola', 'Pia', 'Zoë', 'Kim'], 'noMatch' => false], $facts['filterCleared']);

        // "Show all your pairs and teams" of "Estimates for": the ones with that person, without "Just me"
        self::assertSame(['scrolled' => [['step', 'start']], 'shown' => ['Anna Tom Grandma'], 'height' => ['', '768px', 768], 'finding' => [true, false]], $facts['all']);

        // "Choose people…" of "Estimates for": one person is a pair, more are a team
        self::assertSame([
            'steps' => [
                ['codes' => 'TOM', 'chips' => ['Tomáš'], 'label' => 'Show for you two', 'disabled' => false],
                ['codes' => 'ANNA,TOM', 'chips' => ['Anna', 'Tomáš'], 'label' => 'Show for your team (3)', 'disabled' => false],
                ['codes' => '', 'chips' => [], 'label' => 'Tick at least one person', 'disabled' => true],
            ],
            'scrolled' => [['tapped', 'nearest']],
        ], $facts['pairOrTeam']);
        self::assertSame([100, 140, 100], $facts['stays'], 'the chips grow by a line: the row stays under the finger');
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/line-up-people-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $crashed = $facts['crashed'] ?? null;
        self::assertNull($crashed, is_string($crashed) ? $crashed : '');

        return $facts;
    }
}
