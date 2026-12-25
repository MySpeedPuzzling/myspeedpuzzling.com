<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Replace Tom, or make it a team?": somebody else is picked for a pair that has a person already
 * (docs/features/pairs-and-teams/README.md). What would be saved after each answer - the real controller, Bootstrap and
 * Tom Select in jsdom (tests/copuzzler-picker-third-harness.mjs).
 */
final class CoPuzzlerPickerThirdPersonScriptTest extends TestCase
{
    public function testTheAnswersOfTheQuestion(): void
    {
        $facts = $this->facts(['words', 'cancel', 'replace', 'team', 'teamAfterAnother', 'doubleTap', 'typed', 'pending', 'several']);

        // Asked, nothing changed yet; a name is only ever a name
        self::assertSame([
            'sent' => ['#TOM'],
            'mode' => 'pair',
            'open' => true,
            'focus' => 'third',
            'words' => ['Replace Tom %new%?', 'Tom %new% stays, Eva joins.', 'Replace Tom %new%'],
        ], $facts['words']);

        self::assertSame(['sent' => ['#TOM'], 'mode' => 'pair', 'open' => false, 'focus' => 'pair'], $facts['cancel']);
        self::assertSame(['sent' => ['#EVA'], 'mode' => 'pair', 'open' => false, 'focus' => 'change'], $facts['replace']);
        self::assertSame(['sent' => ['#TOM', '#EVA'], 'mode' => 'team', 'open' => false, 'focus' => 'team'], $facts['team']);
        self::assertSame(['sent' => ['#TOM', '#EVA'], 'mode' => 'team', 'open' => false, 'focus' => 'team', 'name' => ''], $facts['teamAfterAnother'], 'These three, and not the name of the team put together before.');
        self::assertSame(['sent' => ['#TOM'], 'mode' => 'pair', 'open' => true, 'focus' => 'third'], $facts['doubleTap'], 'The second tap on a person is no answer.');
        self::assertSame(['sent' => ['#TOM', 'Aunt Zoe'], 'mode' => 'team', 'open' => false, 'focus' => 'team', 'asked' => 'Tom %new% stays, Aunt Zoe joins.'], $facts['typed']);
        self::assertSame(['sent' => ['Aunt Zoe'], 'mode' => 'pair', 'open' => false, 'focus' => 'change'], $facts['pending']);

        // More than one person is a team anyway, Tom stays: nothing to ask
        self::assertSame(['#TOM', 'Aunt Zoe', 'Uncle Bob'], $facts['several']['sent']);
        self::assertSame('team', $facts['several']['mode']);
        self::assertFalse($facts['several']['open']);
    }

    /** The next one moves up: as many teams as ever, in their order */
    public function testATeamWithAnUnclaimedSpotIsNotOffered(): void
    {
        self::assertSame(['offered' => ['first', 'second', 'third', 'fourth']], $this->facts(['teamsOffered'])['teamsOffered']);
    }

    public function testDoneIsOnlyWhereTheCardFoldsUp(): void
    {
        self::assertSame(['withSolo' => true, 'open' => true, 'withoutSolo' => false], $this->facts(['done'])['done']);
    }

    public function testSomebodyElseIsAskedOnlyBelowSomebody(): void
    {
        self::assertSame(['nobody' => false, 'picked' => true, 'offered' => true], $this->facts(['searchLabel'])['searchLabel']);
    }

    /**
     * @param list<string> $scenarios
     * @return array<string, array<string, mixed>>
     */
    private function facts(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/copuzzler-picker-third-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
