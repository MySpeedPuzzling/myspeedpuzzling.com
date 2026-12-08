<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\SetLeagueDivisionPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleChoice;

/**
 * The organiser's "Puzzles this season" choices (league-division-puzzles): only the pairs listed change, null = back to
 * automatic, a refused message changes nothing.
 */
final class SetLeagueDivisionPuzzlesHandlerTest extends LeagueHandlerTestCase
{
    private const string LEAGUE = LeagueFixture::LEAGUE_PAIRS;
    private const string COMPETITIVE = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
    private const string RELAXED = LeagueFixture::LEAGUE_DIVISION_RELAXED;

    public function testChoicesAreSavedChangedAndCleared(): void
    {
        $this->messageBus->dispatch(new SetLeagueDivisionPuzzles(self::LEAGUE, [
            new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_6000, true),
            new LeagueDivisionPuzzleChoice(self::COMPETITIVE, PuzzleFixture::PUZZLE_5000, false),
        ], false));
        $this->clear();

        self::assertSame(['f', 't'], $this->choices());
        self::assertFalse((bool) $this->connection->fetchOne('SELECT puzzle_top_times FROM league WHERE id = :id', ['id' => self::LEAGUE]));

        // Changed, one cleared, the flag untouched when not given
        $this->messageBus->dispatch(new SetLeagueDivisionPuzzles(self::LEAGUE, [
            new LeagueDivisionPuzzleChoice(self::COMPETITIVE, PuzzleFixture::PUZZLE_5000, true),
            new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_6000, null),
        ]));
        $this->clear();

        self::assertSame(['t'], $this->choices());
        self::assertSame(PuzzleFixture::PUZZLE_5000, $this->connection->fetchOne('SELECT puzzle_id FROM league_division_puzzle WHERE league_id = :id', ['id' => self::LEAGUE]));
        self::assertFalse((bool) $this->connection->fetchOne('SELECT puzzle_top_times FROM league WHERE id = :id', ['id' => self::LEAGUE]));

        // Clearing a pair that has no choice is fine
        $this->messageBus->dispatch(new SetLeagueDivisionPuzzles(self::LEAGUE, [new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_1000_05, null)], true));
        $this->clear();
        self::assertSame(['t'], $this->choices());
        self::assertTrue((bool) $this->connection->fetchOne('SELECT puzzle_top_times FROM league WHERE id = :id', ['id' => self::LEAGUE]));
    }

    public function testAStoredChoiceForAPuzzleNoLongerOnANightCanStillBeCleared(): void
    {
        $this->messageBus->dispatch(new SetLeagueDivisionPuzzles(self::LEAGUE, [new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_5000, true)]));
        $this->connection->executeStatement('DELETE FROM competition_round_puzzle WHERE puzzle_id = :puzzle AND round_id IN (:a, :b)', ['puzzle' => PuzzleFixture::PUZZLE_5000, 'a' => LeagueFixture::round('a', 'competitive', 5), 'b' => LeagueFixture::round('b', 'competitive', 5)]);
        $this->clear();

        // Setting it again is refused - it is no puzzle of the league's nights now
        $this->assertRefused([new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_5000, false)], 'choices[0].puzzleId', LeagueInputRefused::UNKNOWN);

        $this->messageBus->dispatch(new SetLeagueDivisionPuzzles(self::LEAGUE, [new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_5000, null)]));
        $this->clear();
        self::assertSame([], $this->choices());
    }

    public function testRefusalsChangeNothing(): void
    {
        $valid = new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_6000, true);

        // Not a division of the league (a side's id) / a puzzle of no night / the same pair twice
        $this->assertRefused([$valid, new LeagueDivisionPuzzleChoice(LeagueFixture::LEAGUE_GROUP_NORTH, PuzzleFixture::PUZZLE_6000, true)], 'choices[1].divisionId', LeagueInputRefused::UNKNOWN);
        $this->assertRefused([$valid, new LeagueDivisionPuzzleChoice(self::COMPETITIVE, PuzzleFixture::PUZZLE_500_01, true)], 'choices[1].puzzleId', LeagueInputRefused::UNKNOWN);
        $this->assertRefused([$valid, new LeagueDivisionPuzzleChoice(self::RELAXED, PuzzleFixture::PUZZLE_6000, false)], 'choices[1]', LeagueInputRefused::DUPLICATE);

        self::assertSame([], $this->choices());
        self::assertTrue((bool) $this->connection->fetchOne('SELECT puzzle_top_times FROM league WHERE id = :id', ['id' => self::LEAGUE]));
    }

    /**
     * @param list<LeagueDivisionPuzzleChoice> $choices
     */
    private function assertRefused(array $choices, string $field, string $reason): void
    {
        try {
            $this->messageBus->dispatch(new SetLeagueDivisionPuzzles(self::LEAGUE, $choices, false));
            self::fail('LeagueInputRefused expected: ' . $field);
        } catch (LeagueInputRefused $exception) {
            self::assertSame([$field, $reason], [$exception->field, $exception->reason]);
        }

        $this->clear();
    }

    /**
     * @return list<string> the stored `shown` values, by puzzle
     */
    private function choices(): array
    {
        /** @var list<string> $values */
        $values = $this->connection->fetchFirstColumn("SELECT CASE WHEN shown THEN 't' ELSE 'f' END FROM league_division_puzzle WHERE league_id = :id ORDER BY shown", ['id' => self::LEAGUE]);

        return $values;
    }
}
