<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\RevealRoundPuzzleNow;
use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzlesKeptByRelatedRounds;
use SpeedPuzzling\Web\Services\SecretPuzzleKeptMessage;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

final class SetCompetitionRoundPuzzlesHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
    }

    public function testKeepsRemovesAndAttaches(): void
    {
        $keptRoundPuzzleId = $this->roundPuzzleIdOf(CompetitionRoundFixture::ROUND_WJPC_FINAL, PuzzleFixture::PUZZLE_1000_01);

        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles(
            roundId: CompetitionRoundFixture::ROUND_WJPC_FINAL,
            puzzleIds: [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03],
        ));

        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03],
            $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL),
        );
        // A kept puzzle keeps its assignment (and with it its hide setting)
        self::assertSame($keptRoundPuzzleId, $this->roundPuzzleIdOf(CompetitionRoundFixture::ROUND_WJPC_FINAL, PuzzleFixture::PUZZLE_1000_01));
    }

    public function testAPuzzleInAnotherRoundOfTheCategoryIsAccepted(): void
    {
        // PUZZLE_500_01 is in the solo Qualification Round already - the solo Final may share it (shared puzzles, S2)
        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles(
            roundId: CompetitionRoundFixture::ROUND_WJPC_FINAL,
            puzzleIds: [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_500_01],
        ));

        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_500_01],
            $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL),
        );
        self::assertContains(PuzzleFixture::PUZZLE_500_01, $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION));
    }

    /**
     * Hidden on the event's own pages only: the site-wide dates say nothing of it.
     */
    public function testAPuzzleAnotherRoundOfTheEventKeepsSecretIsRefusedUntilItIsRevealedThere(): void
    {
        $this->keepSecret(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_500_01);
        $before = $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $message = new SetCompetitionRoundPuzzles(CompetitionRoundFixture::ROUND_WJPC_FINAL, [...$before, PuzzleFixture::PUZZLE_500_01]);

        $refusal = null;

        try {
            $this->messageBus->dispatch($message);
        } catch (Throwable $refusal) {
        }

        self::assertInstanceOf(PuzzleIsStillSecret::class, $refusal);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $refusal->keptBy?->roundId);
        self::assertNull($refusal->keptBy->until);
        self::assertEqualsCanonicalizing($before, $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL));

        $this->messageBus->dispatch(new RevealRoundPuzzleNow($this->roundPuzzleIdOf(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_500_01)));
        $this->messageBus->dispatch($message);
        self::assertEqualsCanonicalizing([...$before, PuzzleFixture::PUZZLE_500_01], $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL));
    }

    /**
     * What stands on the round already is no news: the same list again, and a change of another puzzle, go through.
     */
    public function testAPuzzleTheRoundHasAlreadyStaysWhateverAnotherRoundKeepsSecret(): void
    {
        $this->keepSecret(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_500_01);
        $this->database->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) VALUES (gen_uuid_v7(), :round, :puzzle, false)',
            ['round' => CompetitionRoundFixture::ROUND_WJPC_FINAL, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        $same = $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $rowId = $this->roundPuzzleIdOf(CompetitionRoundFixture::ROUND_WJPC_FINAL, PuzzleFixture::PUZZLE_500_01);

        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles(CompetitionRoundFixture::ROUND_WJPC_FINAL, $same));
        self::assertEqualsCanonicalizing($same, $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL));

        $changed = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_03];
        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles(CompetitionRoundFixture::ROUND_WJPC_FINAL, $changed));
        self::assertEqualsCanonicalizing($changed, $this->puzzleIdsOf(CompetitionRoundFixture::ROUND_WJPC_FINAL));
        self::assertSame($rowId, $this->roundPuzzleIdOf(CompetitionRoundFixture::ROUND_WJPC_FINAL, PuzzleFixture::PUZZLE_500_01));
    }

    /**
     * Another event of the series keeps it too; an event with nothing in common neither refuses nor tells anything.
     */
    public function testOnlyRoundsNearbyKeepAPuzzleBack(): void
    {
        $query = self::getContainer()->get(GetPuzzlesKeptByRelatedRounds::class);
        $keptBy = static function (string $roundId) use ($query): null|string {
            $kept = $query->among([PuzzleFixture::PUZZLE_1000_05], $roundId);

            return isset($kept[PuzzleFixture::PUZZLE_1000_05]) ? $kept[PuzzleFixture::PUZZLE_1000_05]->roundId : null;
        };
        $this->database->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (gen_uuid_v7(), :round, :puzzle)',
            ['round' => CompetitionSeriesFixture::ROUND_EJJ_69, 'puzzle' => PuzzleFixture::PUZZLE_1000_05],
        );
        self::assertNull($keptBy(CompetitionSeriesFixture::ROUND_EJJ_68), 'Not secret there: nothing to keep.');

        $this->keepSecret(CompetitionSeriesFixture::ROUND_EJJ_69, PuzzleFixture::PUZZLE_1000_05);
        $rounds = [CompetitionSeriesFixture::ROUND_EJJ_68, CompetitionRoundFixture::ROUND_WJPC_FINAL, CompetitionRoundFixture::ROUND_CZECH_FINAL];
        self::assertSame([CompetitionSeriesFixture::ROUND_EJJ_69, null, null], array_map($keptBy, $rounds));

        // An event outside the series, brought into its league by a night
        $this->database->executeStatement(
            <<<SQL
WITH new_league AS (
    INSERT INTO league (id, name, slug, series_id, category, rules, created_at)
    SELECT gen_uuid_v7(), 'Lantern Street League', 'lantern-street-league', series_id, 'solo', '{}', CAST(:now AS timestamp) FROM competition WHERE id = :edition
    RETURNING id
), new_week AS (
    INSERT INTO league_week (id, league_id, position) SELECT gen_uuid_v7(), id, 1 FROM new_league RETURNING id
)
INSERT INTO league_week_round (id, week_id, round_id) SELECT gen_uuid_v7(), id, :round FROM new_week
SQL,
            ['now' => TestClock::sqlParameter(), 'edition' => CompetitionSeriesFixture::EDITION_EJJ_69, 'round' => CompetitionRoundFixture::ROUND_WJPC_FINAL],
        );
        self::assertSame([CompetitionSeriesFixture::ROUND_EJJ_69, CompetitionSeriesFixture::ROUND_EJJ_69, null], array_map($keptBy, $rounds));
    }

    /**
     * The night, the puzzle and the moment only for who runs that night.
     */
    public function testWhoDoesNotRunTheOtherNightReadsNeitherItNorThePuzzle(): void
    {
        $this->keepSecret(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_500_01);
        $kept = self::getContainer()->get(GetPuzzlesKeptByRelatedRounds::class)->among([PuzzleFixture::PUZZLE_500_01], CompetitionRoundFixture::ROUND_WJPC_FINAL)[PuzzleFixture::PUZZLE_500_01];
        $message = self::getContainer()->get(SecretPuzzleKeptMessage::class);

        $organiser = $message->forViewer($kept, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString($kept->puzzleName, $organiser);
        self::assertStringContainsString($kept->roundName, $organiser);
        self::assertStringContainsString('Reveal it there first', $organiser);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, null] as $viewerId) {
            $other = $message->forViewer($kept, $viewerId);
            self::assertStringContainsString('One of the puzzles is still secret', $other);
            self::assertStringNotContainsString($kept->puzzleName, $other);
            self::assertStringNotContainsString($kept->roundName, $other);
            self::assertStringNotContainsString($kept->competitionName, $other);
        }
    }

    private function keepSecret(string $roundId, string $puzzleId): void
    {
        self::assertSame(1, $this->database->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'entirely', reveal_mode = 'manual', reveal_at = NULL WHERE round_id = :round AND puzzle_id = :puzzle",
            ['round' => $roundId, 'puzzle' => $puzzleId],
        ));
    }

    /**
     * @return list<string>
     */
    private function puzzleIdsOf(string $roundId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT puzzle_id FROM competition_round_puzzle WHERE round_id = :roundId', ['roundId' => $roundId]);

        return $ids;
    }

    private function roundPuzzleIdOf(string $roundId, string $puzzleId): string
    {
        $id = $this->database->fetchOne(
            'SELECT id FROM competition_round_puzzle WHERE round_id = :roundId AND puzzle_id = :puzzleId',
            ['roundId' => $roundId, 'puzzleId' => $puzzleId],
        );
        self::assertIsString($id);

        return $id;
    }
}
