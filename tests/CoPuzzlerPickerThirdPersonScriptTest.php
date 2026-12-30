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

    /** A guest never sees the result: whoever has an account stands above */
    public function testAGuestIsTheLastRowBelowThePeopleOfThatName(): void
    {
        self::assertSame([
            'known' => [['*Tom %new%', '+Tom'], ['#TOM']],
            'nobody' => [['*+Aunt Zoe'], ['Aunt Zoe']],
        ], $this->facts(['guestLast'])['guestLast']);
    }

    /** "yesterday" stood at a team of today from noon on: the hours were counted, not the days */
    public function testTogetherTodayIsTodayAtEveryHour(): void
    {
        /** @var array{words: array<string, list<string>>, onTheCard: bool, order: list<string>} $facts */
        $facts = $this->facts(['calendarDays'])['calendarDays'];

        // A day that is still to come on this device is today
        self::assertSame(['today, today, yesterday, 2 days ago, 13 days ago, 2 weeks ago'], array_keys($facts['words']), print_r($facts['words'], true));
        self::assertCount(28, array_merge(...array_values($facts['words'])), 'seven days in four zones, four times a day');
        self::assertTrue($facts['onTheCard'], 'the team says it too');
        self::assertSame(['code:eva', 'code:tom', 'code:jan'], $facts['order'], '30 days ago is recent until midnight, 31 is not');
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
